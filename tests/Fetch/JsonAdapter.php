<?php

declare(strict_types=1);

namespace App\Tests\Fetch;

use App\Entity\SourcePlace;
use App\Source\Deadline;
use App\Source\DetailAdapter;
use App\Source\DetailData;
use App\Source\ListingData;
use App\Source\ParsedPage;
use App\Source\PlaceRef;
use App\Source\RawResponse;
use App\Source\SourceAdapter;
use App\Source\SourceBlocked;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\RateLimiter\Policy\NoLimiter;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * A site whose response is JSON, one object per listing and one per detail, so that a test can write each
 * response it needs. Set $broken to make the parser throw, or $misreadPrices to make it add that much to every price.
 *
 * Its detail answers as a site does: 200 with the detail in the body, 202 a redirect that fetchDetail() follows
 * once, 403 a block, 404 gone, any other status an answer that the parser does not know. Each request ends by the
 * deadline, through Deadline::wait() with a 30 s timeout, as the adapters of the sites do.
 *
 * @phpstan-type JsonAd array{id: string, price: ?int, bumped?: string, title?: string, previous?: int, places?: list<array{?string, string}>}
 * @phpstan-type JsonDetail array{id: string, description?: string, photos?: list<string>, attributes?: list<array{label: string, values: non-empty-list<string>}>, rooms?: float}
 */
final class JsonAdapter implements SourceAdapter, DetailAdapter
{
    public ?\Throwable $broken = null;
    public int $misreadPrices = 0;

    public function __construct(private ?HttpClientInterface $client = null, private ClockInterface $clock = new Clock())
    {
    }

    /**
     * @param list<JsonAd>     $ads
     * @param list<JsonDetail> $details
     */
    public static function body(array $ads, array $details = []): string
    {
        return json_encode(['ads' => $ads, 'details' => $details], \JSON_THROW_ON_ERROR);
    }

    public function fetchPage(SourcePlace $place, int $page): RawResponse
    {
        throw new \LogicException('The tests store their responses themselves.');
    }

    public function parse(RawResponse $response, SourcePlace $place): ParsedPage
    {
        if (null !== $this->broken) {
            throw $this->broken;
        }
        /** @var array{ads: list<JsonAd>, details: list<JsonDetail>} $body */
        $body = json_decode($response->body, true, flags: \JSON_THROW_ON_ERROR);
        $items = [];
        foreach ($body['ads'] as $ad) {
            $items[] = new ListingData(
                externalId: $ad['id'],
                url: 'https://example.invalid/'.$ad['id'],
                title: $ad['title'] ?? 'Stan '.$ad['id'],
                places: array_map(static fn (array $ref): PlaceRef => new PlaceRef(...$ref), $ad['places'] ?? []),
                priceEur: null === $ad['price'] ? null : $ad['price'] + $this->misreadPrices,
                previousPriceEur: $ad['previous'] ?? null,
                areaM2: 50.0,
                rooms: 2.0,
                floor: 1.0,
                floorTo: 1.0,
                lat: null,
                lon: null,
                precision: null,
                privateSeller: false,
                photoUrl: null,
                publishedAt: null,
                bumpedAt: new \DateTimeImmutable($ad['bumped'] ?? '2026-12-13 08:00 UTC'),
                promoted: false,
            );
        }

        return new ParsedPage($items, true, details: array_map(self::detail(...), $body['details']));
    }

    public function fetchDetail(string $externalId, string $url, \DateTimeImmutable $deadline): RawResponse
    {
        $first = $this->get($url, $deadline);
        if (202 !== $first->status) {
            return $first;
        }
        $followed = $this->get($url.'?followed', $deadline);
        if (202 === $followed->status) {
            throw new \UnexpectedValueException('The followed request redirected again.');
        }

        return new RawResponse($followed->url, $followed->status, $followed->headers, $followed->body, $first);
    }

    public function parseDetail(RawResponse $response, string $externalId): ?DetailData
    {
        if (202 === $response->status) {
            return null;
        }
        if (403 === $response->status) {
            throw new SourceBlocked('HTTP 403');
        }
        if (404 === $response->status) {
            return new DetailData($externalId, gone: true);
        }
        if (200 !== $response->status) {
            throw new \UnexpectedValueException(\sprintf('HTTP %d is not a known answer.', $response->status));
        }
        /** @var array{ads: list<JsonAd>, details: list<JsonDetail>} $body */
        $body = json_decode($response->body, true, flags: \JSON_THROW_ON_ERROR);

        return self::detail($body['details'][0] ?? throw new \UnexpectedValueException('No detail in the body.'));
    }

    private function get(string $url, \DateTimeImmutable $deadline): RawResponse
    {
        $client = $this->client ?? throw new \LogicException('Give the adapter an HTTP client to fetch details.');
        $response = $client->request('GET', $url, Deadline::wait(new NoLimiter(), $this->clock, $deadline, 30));

        return new RawResponse($url, $response->getStatusCode(), $response->getHeaders(false), $response->getContent(false));
    }

    /** @param JsonDetail $detail */
    private static function detail(array $detail): DetailData
    {
        return new DetailData(
            externalId: $detail['id'],
            description: $detail['description'] ?? null,
            photos: $detail['photos'] ?? [],
            attributes: $detail['attributes'] ?? [],
            rooms: $detail['rooms'] ?? null,
        );
    }
}
