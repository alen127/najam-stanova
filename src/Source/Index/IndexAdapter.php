<?php

declare(strict_types=1);

namespace App\Source\Index;

use App\Entity\LocationPrecision;
use App\Entity\SourcePlace;
use App\Source\Deadline;
use App\Source\ListingData;
use App\Source\ParsedPage;
use App\Source\RawResponse;
use App\Source\Source;
use App\Source\SourceAdapter;
use App\Source\SourceBlocked;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\JsonStreamer\StreamReaderInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\TypeInfo\Type;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads the data of Index's search page, React Router's "single fetch": the path of the page with ".data", in the
 * turbo-stream format. docs/sources/index.md has the details.
 */
#[AsTaggedItem(Source::Index->value)]
final class IndexAdapter implements SourceAdapter
{
    private const string BASE = 'https://www.index.hr/oglasi';
    /** The search without a place in its path. For a place it answers with a redirect to the path of the place. */
    private const string SEARCH = '/nekretnine/najam-stanova/pretraga';
    private const int NEWEST = 4;
    private const int SECONDS_TO_KEEP_A_PATH = 86400;
    private const string USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';
    private const int TIMEOUT = 30;

    /** @param StreamReaderInterface<covariant array<string, mixed>> $reader */
    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly StreamReaderInterface $reader,
        private readonly CacheItemPoolInterface $redirectPaths,
        private readonly RateLimiterFactoryInterface $indexRequestLimiter,
        private readonly ClockInterface $clock,
    ) {
    }

    public function fetchPage(SourcePlace $place, int $page): RawResponse
    {
        $id = $place->externalId ?? throw new \InvalidArgumentException('An Index place has an id.');
        $query = http_build_query(['searchQuery' => json_encode([
            'category' => 'najam-stanova',
            'module' => 'nekretnine',
            self::filter($place) => [$id],
            'sortOption' => self::NEWEST,
        ] + ($page > 1 ? ['page' => $page] : []), \JSON_THROW_ON_ERROR)], '', '&', \PHP_QUERY_RFC3986);

        $known = $this->redirectPaths->getItem('index.path.'.$id);
        $response = $this->get(($known->isHit() && \is_string($path = $known->get()) ? $path : self::SEARCH).'.data?'.$query);
        $redirect = self::redirect($response);
        if (null === $redirect) {
            return $response;
        }
        $followed = $this->get($redirect.'.data?'.$query, $response);
        if (null !== $again = self::redirect($followed)) {
            throw new \UnexpectedValueException(\sprintf('Index redirected the followed request to %s.', $again));
        }
        if (200 === $followed->status) {
            $this->redirectPaths->save($known->set($redirect)->expiresAfter(self::SECONDS_TO_KEEP_A_PATH));
        }

        return $followed;
    }

    public function parse(RawResponse $response, SourcePlace $place): ParsedPage
    {
        if (null !== self::redirect($response)) {
            return new ParsedPage([], false);
        }
        // Cloudflare answers a block or a challenge with an HTML page, mostly with 403, 429 or 503.
        if (200 !== $response->status || !str_starts_with($response->body, '[')) {
            throw new SourceBlocked(\sprintf('HTTP %d, %s', $response->status, $response->headers['content-type'][0] ?? 'no content type'));
        }
        $listing = self::at(TurboStream::decode($response->body), 'routes/seo-page', 'data', 'data', 'listing');
        $ads = self::at($listing, 'ads');
        if (!\is_array($listing) || !\array_key_exists('nextPage', $listing) || !\is_array($ads)) {
            throw new \UnexpectedValueException('No listing with ads in the response.');
        }

        $items = $skipped = [];
        foreach (array_values($ads) as $i => $ad) {
            try {
                /** @var Ad $read */
                $read = $this->reader->read(json_encode($ad, \JSON_THROW_ON_ERROR), Type::object(Ad::class));
                $items[] = $this->item($read, $place);
            } catch (\Throwable $e) {
                $skipped[] = \sprintf('ad %d of the page: %s', $i + 1, $e->getMessage());
            }
        }

        return new ParsedPage($items, null === $listing['nextPage'], $skipped);
    }

    private static function filter(SourcePlace $place): string
    {
        return match ($place->depth()) {
            0 => 'includeCountyIds',
            1 => 'includeCityIds',
            default => throw new \LogicException('Index is searched by county or by city.'),
        };
    }

    private function get(string $path, ?RawResponse $redirectedFrom = null, ?\DateTimeImmutable $deadline = null): RawResponse
    {
        $bound = Deadline::wait($this->indexRequestLimiter->create(), $this->clock, $deadline, self::TIMEOUT);
        $url = self::BASE.$path;
        $response = $this->client->request('GET', $url, [
            'headers' => ['User-Agent' => self::USER_AGENT, 'Accept-Language' => 'hr-HR,hr;q=0.9,en;q=0.5'],
            'max_redirects' => 0,
            'timeout' => self::TIMEOUT,
        ] + $bound);

        return new RawResponse($url, $response->getStatusCode(), $response->getHeaders(false), $response->getContent(false), $redirectedFrom);
    }

    /** The path that a 202 with React Router's SingleFetchRedirect points to. */
    private static function redirect(RawResponse $response): ?string
    {
        if (202 !== $response->status) {
            return null;
        }
        try {
            $data = TurboStream::decode($response->body);
        } catch (\UnexpectedValueException|\JsonException) {
            return null;
        }
        $to = 'SingleFetchRedirect' === self::at($data, '__plugin') ? self::at($data, 'args', 0, 'redirect') : null;
        $path = \is_string($to) ? parse_url($to, \PHP_URL_PATH) : null;

        return \is_string($path) && str_starts_with($path, '/') ? $path : null;
    }

    private function item(Ad $ad, SourcePlace $searched): ListingData
    {
        $places = $ad->places();
        if ($places[$searched->depth()]->externalId !== $searched->externalId) {
            throw new \UnexpectedValueException('The ad is not in the place that was searched.');
        }
        $point = null !== $ad->latitude && null !== $ad->longitude && ListingData::isInCroatia($ad->latitude, $ad->longitude);
        $area = $ad->summary->area;

        return new ListingData(
            externalId: (string) $ad->code,
            url: self::BASE.$ad->url,
            title: $ad->title,
            places: \array_slice($places, $searched->depth() + 1),
            priceEur: self::monthly($ad->price, $ad->rentPriceType),
            previousPriceEur: null === $ad->previousPrice ? null : self::monthly($ad->previousPrice, $ad->rentPriceType),
            areaM2: null !== $area && $area > 1 ? $area : null,
            rooms: null === $ad->summary->numberOfRooms ? null : min(5.0, $ad->summary->numberOfRooms),
            // The list has no floor. The detail has one: docs/sources/index.md.
            floor: null,
            floorTo: null,
            lat: $point ? $ad->latitude : null,
            lon: $point ? $ad->longitude : null,
            precision: $point ? ($ad->isPreciseLocation ? LocationPrecision::Exact : LocationPrecision::Approximate) : null,
            privateSeller: !$ad->legalEntity,
            photoUrl: isset($ad->images[0]) ? self::BASE.'/api/image/direct/'.$ad->images[0] : null,
            // A renewed ad that is not promoted shows the renewal in postedTime too: its first publication is unknown.
            publishedAt: $ad->postedTime == $ad->renewalTime ? null : $ad->postedTime,
            bumpedAt: $ad->renewalTime ?? $ad->postedTime,
            promoted: $ad->isPromoted,
        );
    }

    /** Index also has rents for a day ("80 €/dan"), which would be the cheapest flats in the table. */
    private static function monthly(float $price, int $rentPriceType): ?int
    {
        return 1 === $rentPriceType && $price > 1 ? (int) round($price) : null;
    }

    private static function at(mixed $value, int|string ...$keys): mixed
    {
        foreach ($keys as $key) {
            $value = \is_array($value) ? $value[$key] ?? null : null;
        }

        return $value;
    }
}
