<?php

declare(strict_types=1);

namespace App\Tests\Listing;

use App\Entity\SourcePlace;
use App\Source\ListingData;
use App\Source\ParsedPage;
use App\Source\PlaceRef;
use App\Source\RawResponse;
use App\Source\Source;
use App\Source\SourceAdapter;

/**
 * A site whose list is a JSON array, one object per listing, so that a test can write each response it needs.
 * Set $broken to make the parser throw, or $misreadPrices to make it add that much to every price.
 */
final class JsonAdapter implements SourceAdapter
{
    public ?\Throwable $broken = null;
    public int $misreadPrices = 0;

    /**
     * @param list<array{id: string, price: ?int, bumped?: string, title?: string, previous?: int, places?: list<array{string, string}>}> $ads
     */
    public static function body(array $ads): string
    {
        return json_encode($ads, \JSON_THROW_ON_ERROR);
    }

    public function source(): Source
    {
        return Source::Njuskalo;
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
        /** @var list<array{id: string, price: ?int, bumped?: string, title?: string, previous?: int, places?: list<array{string, string}>}> $ads */
        $ads = json_decode($response->body, true, flags: \JSON_THROW_ON_ERROR);
        $items = [];
        foreach ($ads as $ad) {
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

        return new ParsedPage($items, true);
    }
}
