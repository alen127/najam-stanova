<?php

declare(strict_types=1);

namespace App\Scraper\Index;

use App\Entity\LocationPrecision;
use App\Entity\SourcePlace;
use App\Scraper\Deadline;
use App\Scraper\DetailAdapterInterface;
use App\Scraper\DetailData;
use App\Scraper\Exception\SourceBlockedException;
use App\Scraper\Index\Json\Ad;
use App\Scraper\Index\Json\DetailAd;
use App\Scraper\Index\Json\Form;
use App\Scraper\Index\Json\FormAttribute;
use App\Scraper\Index\Json\FormGroup;
use App\Scraper\Index\Json\FormOption;
use App\Scraper\LabelParser;
use App\Scraper\ListingData;
use App\Scraper\ParsedPage;
use App\Scraper\RawResponse;
use App\Scraper\Source;
use App\Scraper\SourceAdapterInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\JsonStreamer\StreamReaderInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\TypeInfo\Type;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads the data of Index's search page and of an ad's page, React Router's "single fetch": the path of the page
 * with ".data", in the turbo-stream format. docs/sources/index.md has the details.
 */
#[AsTaggedItem(Source::Index->value)]
final class IndexAdapter implements SourceAdapterInterface, DetailAdapterInterface
{
    private const string BASE = 'https://www.index.hr/oglasi';
    /** The search without a place in its path. For a place it answers with a redirect to the path of the place. */
    private const string SEARCH = '/nekretnine/najam-stanova/pretraga';
    private const int SORT_NEWEST = 4;
    private const int SECONDS_TO_KEEP_A_PATH = 86400;
    /** Firefox ESR 153, supported until its successor in 2027 (https://endoflife.date/firefox). A browser past its end of life looks like a bot. */
    private const string USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64; rv:153.0) Gecko/20100101 Firefox/153.0';
    private const int TIMEOUT = 30;
    private const array SHOWN_FROM_COLUMNS = ['numberOfRooms', 'area', 'flatFloorPosition', 'propertyCode'];

    /** @param StreamReaderInterface<covariant array<string, mixed>> $reader */
    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly StreamReaderInterface $reader,
        private readonly CacheItemPoolInterface $redirectPaths,
        #[Target('index_request')]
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
            self::placeFilterKey($place) => [$id],
            'sortOption' => self::SORT_NEWEST,
        ] + ($page > 1 ? ['page' => $page] : []), \JSON_THROW_ON_ERROR)], '', '&', \PHP_QUERY_RFC3986);

        $cachedPath = $this->redirectPaths->getItem('index.path.'.$id);
        $response = $this->get(($cachedPath->isHit() && \is_string($path = $cachedPath->get()) ? $path : self::SEARCH).'.data?'.$query);
        $redirect = self::redirectPath($response);
        if (null === $redirect) {
            return $response;
        }
        $followed = $this->get($redirect.'.data?'.$query, $response);
        if (null !== $again = self::redirectPath($followed)) {
            throw new \UnexpectedValueException(\sprintf('Index redirected the followed request to %s.', $again));
        }
        if (200 === $followed->status) {
            $this->redirectPaths->save($cachedPath->set($redirect)->expiresAfter(self::SECONDS_TO_KEEP_A_PATH));
        }

        return $followed;
    }

    public function parse(RawResponse $response, SourcePlace $place): ParsedPage
    {
        if (null !== self::redirectPath($response)) {
            return new ParsedPage([], false);
        }
        // Cloudflare answers a block or a challenge with an HTML page, mostly with 403, 429 or 503.
        if (200 !== $response->status || !str_starts_with($response->body, '[')) {
            throw new SourceBlockedException(\sprintf('HTTP %d, %s', $response->status, $response->headers['content-type'][0] ?? 'no content type'));
        }
        $listing = self::at(TurboStream::decode($response->body), 'routes/seo-page', 'data', 'data', 'listing');
        $ads = self::at($listing, 'ads');
        if (!\is_array($listing) || !\array_key_exists('nextPage', $listing) || !\is_array($ads)) {
            throw new \UnexpectedValueException('No listing with ads in the response.');
        }

        $listings = $skipped = [];
        foreach (array_values($ads) as $i => $ad) {
            try {
                /** @var Ad $read */
                $read = $this->reader->read(json_encode($ad, \JSON_THROW_ON_ERROR), Type::object(Ad::class));
                $listings[] = $this->toListingData($read, $place);
            } catch (\Throwable $e) {
                $skipped[] = \sprintf('ad %d of the page: %s', $i + 1, $e->getMessage());
            }
        }

        return new ParsedPage($listings, null === $listing['nextPage'], $skipped);
    }

    public function fetchDetail(string $externalId, string $url, \DateTimeImmutable $deadline): RawResponse
    {
        if (!str_starts_with($url, self::BASE.'/')) {
            throw new \InvalidArgumentException(\sprintf('%s is not an address of Index oglasi.', $url));
        }
        $response = $this->get(substr($url, \strlen(self::BASE)).'.data', deadline: $deadline);
        $redirect = self::redirectPath($response);
        if (null === $redirect) {
            return $response;
        }
        $followed = $this->get($redirect.'.data', $response, $deadline);
        if (null !== $again = self::redirectPath($followed)) {
            throw new \UnexpectedValueException(\sprintf('Index redirected the followed request to %s.', $again));
        }

        return $followed;
    }

    public function parseDetail(RawResponse $response, string $externalId): ?DetailData
    {
        if (null !== self::redirectPath($response)) {
            return null;
        }
        // The site's own app can refuse with a turbo-stream body, so a 403 or a 429 is a block whatever it says.
        if (\in_array($response->status, [403, 429], true) || !str_starts_with($response->body, '[')) {
            throw new SourceBlockedException(\sprintf('HTTP %d, %s', $response->status, $response->headers['content-type'][0] ?? 'no content type'));
        }
        if (404 === $response->status && \is_array(self::at(TurboStream::decode($response->body), 'routes/ad-detail', 'error', 'args', 0, 'adNotFound'))) {
            return new DetailData($externalId, gone: true);
        }
        if (200 !== $response->status) {
            throw new \UnexpectedValueException(\sprintf('HTTP %d is not a known answer to a detail request.', $response->status));
        }
        $data = self::at(TurboStream::decode($response->body), 'routes/ad-detail', 'data');
        $decoded = self::at($data, 'ad');
        /** @var DetailAd $ad */
        $ad = $this->reader->read(json_encode($decoded, \JSON_THROW_ON_ERROR), Type::object(DetailAd::class));
        if ((string) $ad->code !== $externalId) {
            throw new \UnexpectedValueException(\sprintf('The detail is of listing %d, not of %s.', $ad->code, $externalId));
        }
        if (1 !== $ad->status) {
            throw new \UnexpectedValueException(\sprintf('The ad has the unknown status %d.', $ad->status));
        }
        /** @var Form $form */
        $form = $this->reader->read(json_encode(self::at($data, 'category'), \JSON_THROW_ON_ERROR), Type::object(Form::class));
        $attributes = self::titledAttributes($form->section, $decoded);
        foreach ($form->groups as $group) {
            array_push($attributes, ...match ($group->type) {
                'ValueWithTitle' => self::titledAttributes($group->attributes, $decoded),
                'ValueOnly' => self::flagAttributes($group->attributeGroups, $decoded),
                default => [],
            });
        }
        $floor = self::floorOfPosition($ad->flatFloorPosition);
        $description = trim($ad->description ?? '');

        return new DetailData(
            externalId: $externalId,
            description: '' === $description ? null : $description,
            photos: array_map(self::photoUrl(...), $ad->images),
            attributes: $attributes,
            floor: $floor,
            floorTo: $floor,
            publishedAt: $ad->postedTime,
        );
    }

    private static function placeFilterKey(SourcePlace $place): string
    {
        return match ($place->depth()) {
            0 => 'includeCountyIds',
            1 => 'includeCityIds',
            default => throw new \LogicException('Index is searched by county or by city.'),
        };
    }

    private function get(string $path, ?RawResponse $redirectedFrom = null, ?\DateTimeImmutable $deadline = null): RawResponse
    {
        $deadlineOptions = Deadline::waitForLimiter($this->indexRequestLimiter->create(), $this->clock, $deadline, self::TIMEOUT);
        $url = self::BASE.$path;
        $response = $this->client->request('GET', $url, [
            'headers' => ['User-Agent' => self::USER_AGENT, 'Accept-Language' => 'hr-HR,hr;q=0.8,en-US;q=0.5,en;q=0.3'],
            'max_redirects' => 0,
            'timeout' => self::TIMEOUT,
        ] + $deadlineOptions);

        return new RawResponse($url, $response->getStatusCode(), $response->getHeaders(false), $response->getContent(false), $redirectedFrom);
    }

    /** The path that a 202 with React Router's SingleFetchRedirect points to. */
    private static function redirectPath(RawResponse $response): ?string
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

    private function toListingData(Ad $ad, SourcePlace $searched): ListingData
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
            priceEur: self::monthlyPrice($ad->price, $ad->rentPriceType),
            previousPriceEur: null === $ad->previousPrice ? null : self::monthlyPrice($ad->previousPrice, $ad->rentPriceType),
            areaM2: null !== $area && $area > 1 ? $area : null,
            rooms: null === $ad->summary->numberOfRooms ? null : min(5.0, $ad->summary->numberOfRooms),
            // The list has no floor. The detail has one: docs/sources/index.md.
            floor: null,
            floorTo: null,
            lat: $point ? $ad->latitude : null,
            lon: $point ? $ad->longitude : null,
            precision: $point ? ($ad->isPreciseLocation ? LocationPrecision::Exact : LocationPrecision::Approximate) : null,
            privateSeller: !$ad->legalEntity,
            photoUrl: isset($ad->images[0]) ? self::photoUrl($ad->images[0]) : null,
            // A renewed ad that is not promoted shows the renewal in postedTime too: its first publication is unknown.
            publishedAt: $ad->postedTime == $ad->renewalTime ? null : $ad->postedTime,
            bumpedAt: $ad->renewalTime ?? $ad->postedTime,
            promoted: $ad->isPromoted,
        );
    }

    /** Index also has rents for a day ("80 €/dan"), which would be the cheapest flats in the table. */
    private static function monthlyPrice(float $price, int $rentPriceType): ?int
    {
        return 1 === $rentPriceType && $price > 1 ? (int) round($price) : null;
    }

    private static function photoUrl(string $path): string
    {
        return self::BASE.'/api/image/direct/'.$path;
    }

    /**
     * A value that no option matches gives no attribute: the schema does not say what it means.
     *
     * @param list<FormAttribute> $fields
     *
     * @return list<array{label: string, values: non-empty-list<string>}>
     */
    private static function titledAttributes(array $fields, mixed $ad): array
    {
        $attributes = [];
        foreach ($fields as $field) {
            $value = self::at($ad, $field->field);
            if (\in_array($field->field, self::SHOWN_FROM_COLUMNS, true) || null === $value) {
                continue;
            }
            $values = [] === $field->options ? self::valueTexts($field, $value) : array_values(array_map(
                static fn (FormOption $option): string => $option->title,
                array_filter($field->options, static fn (FormOption $option): bool => \in_array($option->value, \is_array($value) ? $value : [$value], true)),
            ));
            if ([] !== $values) {
                $attributes[] = ['label' => $field->title, 'values' => $values];
            }
        }

        return $attributes;
    }

    /** @return list<string> */
    private static function valueTexts(FormAttribute $field, mixed $value): array
    {
        return match (true) {
            'Year' === $field->type && \is_string($value) => [new \DateTimeImmutable($value)->setTimezone(new \DateTimeZone('Europe/Zagreb'))->format('Y')],
            \is_int($value), \is_float($value) => [trim(str_replace('.', ',', (string) $value).' '.$field->unit)],
            \is_string($value) && '' !== trim($value) => [trim(trim($value).' '.$field->unit)],
            default => [],
        };
    }

    /**
     * @param list<FormGroup> $groups
     *
     * @return list<array{label: string, values: non-empty-list<string>}>
     */
    private static function flagAttributes(array $groups, mixed $ad): array
    {
        $attributes = [];
        foreach ($groups as $group) {
            $titles = [];
            foreach ($group->attributes as $flag) {
                if (true === self::at($ad, $flag->field)) {
                    $titles[] = $flag->title;
                }
            }
            if ([] !== $titles) {
                $attributes[] = ['label' => $group->name, 'values' => $titles];
            }
        }

        return $attributes;
    }

    private static function floorOfPosition(?int $position): ?float
    {
        return match ($position) {
            31 => LabelParser::NAMED_FLOORS['suteren'],
            1 => LabelParser::NAMED_FLOORS['prizemlje'],
            2 => LabelParser::NAMED_FLOORS['visoko prizemlje'],
            28 => LabelParser::NAMED_FLOORS['potkrovlje'],
            29 => LabelParser::NAMED_FLOORS['visoko potkrovlje'],
            30 => LabelParser::NAMED_FLOORS['penthouse'],
            default => null !== $position && $position >= 3 && $position <= 27 ? $position - 2.0 : null,
        };
    }

    private static function at(mixed $value, int|string ...$keys): mixed
    {
        foreach ($keys as $key) {
            $value = \is_array($value) ? $value[$key] ?? null : null;
        }

        return $value;
    }
}
