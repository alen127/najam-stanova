<?php

declare(strict_types=1);

namespace App\Source;

use App\Entity\LocationPrecision;
use App\Entity\SourcePlace;

require_once '/home/alen/najam-stanova/prototype/turbo.php'; // turbo_decode(); a class of the adapter in the app

final class IndexAdapter implements SourceAdapter
{
    private const string BASE = 'https://www.index.hr/oglasi';

    public function source(): Source
    {
        return Source::Index;
    }

    /** The query names the level of the place in Index's tree. The level is how deep the place sits. */
    public static function filter(SourcePlace $place): string
    {
        return match ($place->depth()) {
            0 => 'includeCountyIds',
            1 => 'includeCityIds',
            default => throw new \LogicException('Index is searched by county or by city.'),
        };
    }

    /**
     * priceEur is a rent for a month. Index also has rents for a day ("80 €/dan"), told apart by rentPriceType:
     * 1 is a month, on all 222 saved ads. Anything else is not a monthly price, and neither is the placeholder 1.
     */
    public static function monthly(float $price, int $rentPriceType): ?int
    {
        return 1 === $rentPriceType && $price > 1 ? (int) round($price) : null;
    }

    public function fetchPage(SourcePlace $place, int $page): RawResponse
    {
        throw new \LogicException('The prototype parses saved responses only.');
    }

    public function parse(RawResponse $response, SourcePlace $place): ParsedPage
    {
        if (200 !== $response->status) {
            throw new SourceBlocked('HTTP '.$response->status);
        }
        $listing = new Node(turbo_decode($response->body))->at('routes/seo-page', 'data', 'data', 'listing');
        $items = $skipped = [];
        foreach ($listing->at('ads')->items() as $ad) {
            try {
                $items[] = $this->item($ad, $place);
            } catch (\Throwable $e) {
                $skipped[] = \sprintf('ad %s: %s', $ad->at('code')->describe(), $e->getMessage());
            }
        }

        return new ParsedPage($items, $listing->at('nextPage')->isNull(), $skipped);
    }

    private function item(Node $ad, SourcePlace $searched): ListingData
    {
        // Every ad has its county, city and settlement, with ids. What lies below the searched place is ours to keep.
        $levels = ['county', 'city', 'settlement'];
        if ($ad->at($levels[$searched->depth()].'Id')->id() !== $searched->externalId) {
            throw new \UnexpectedValueException('The ad is not in the place that was searched.');
        }
        $places = [];
        foreach (\array_slice($levels, $searched->depth() + 1) as $level) {
            $places[] = new PlaceRef($ad->at($level.'Id')->id(), $ad->at($level.'Name')->string());
        }
        $posted = new \DateTimeImmutable($ad->at('postedTime')->string());
        $renewed = $ad->at('renewalTime')->isNull() ? null : new \DateTimeImmutable($ad->at('renewalTime')->string());
        $period = (int) $ad->at('rentPriceType')->number();
        $price = self::monthly($ad->at('price')->number(), $period);
        $previousPrice = $ad->at('previousPrice')->isNull() ? null : self::monthly($ad->at('previousPrice')->number(), $period);
        $area = $ad->at('summary', 'area')->isNull() ? 0.0 : $ad->at('summary', 'area')->number();
        $image = $ad->at('images', 0)->stringOrNull();
        // Index has a point for most ads. A point outside Croatia is a placeholder: (1, 1) was seen.
        $point = !$ad->at('latitude')->isNull() && !$ad->at('longitude')->isNull() && ListingData::isInCroatia($ad->at('latitude')->number(), $ad->at('longitude')->number());

        return new ListingData(
            externalId: $ad->at('code')->id(),
            url: self::BASE.$ad->at('url')->string(),
            title: $ad->at('title')->string(),
            places: $places,
            priceEur: $price,
            previousPriceEur: $previousPrice,
            areaM2: $area > 1 ? $area : null,
            rooms: $ad->at('summary', 'numberOfRooms')->isNull() ? null : min(5.0, $ad->at('summary', 'numberOfRooms')->number()),
            floor: null,
            floorTo: null,
            lat: $point ? $ad->at('latitude')->number() : null,
            lon: $point ? $ad->at('longitude')->number() : null,
            precision: $point ? ($ad->at('isPreciseLocation')->bool() ? LocationPrecision::Exact : LocationPrecision::Approximate) : null,
            privateSeller: !$ad->at('legalEntity')->bool(),
            photoUrl: null === $image ? null : self::BASE.'/api/image/direct/'.$image,
            // A renewed ad that is not promoted shows the renewal in postedTime too: its first publication is unknown.
            publishedAt: $posted == $renewed ? null : $posted,
            bumpedAt: $renewed ?? $posted,
            promoted: $ad->at('isPromoted')->bool(),
        );
    }
}
