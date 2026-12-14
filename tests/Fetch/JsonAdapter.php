<?php

declare(strict_types=1);

namespace App\Tests\Fetch;

use App\Entity\SourcePlace;
use App\Source\DetailData;
use App\Source\ListingData;
use App\Source\ParsedPage;
use App\Source\PlaceRef;
use App\Source\RawResponse;
use App\Source\SourceAdapter;

/**
 * A site whose response is JSON, one object per listing and one per detail, so that a test can write each
 * response it needs. Set $broken to make the parser throw, or $misreadPrices to make it add that much to every price.
 *
 * @phpstan-type JsonAd array{id: string, price: ?int, bumped?: string, title?: string, previous?: int, places?: list<array{?string, string}>}
 * @phpstan-type JsonDetail array{id: string, description?: string, photos?: list<string>, attributes?: list<array{label: string, values: non-empty-list<string>}>, rooms?: float}
 */
final class JsonAdapter implements SourceAdapter
{
    public ?\Throwable $broken = null;
    public int $misreadPrices = 0;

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
        $details = array_map(static fn (array $detail): DetailData => new DetailData(
            externalId: $detail['id'],
            description: $detail['description'] ?? null,
            photos: $detail['photos'] ?? [],
            attributes: $detail['attributes'] ?? [],
            rooms: $detail['rooms'] ?? null,
        ), $body['details']);

        return new ParsedPage($items, true, details: $details);
    }
}
