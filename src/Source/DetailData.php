<?php

declare(strict_types=1);

namespace App\Source;

use App\Entity\LocationPrecision;

/**
 * What a site says about one listing beyond its list card, normalized. A typed value is filled only where the
 * detail is a better source than the list, which the app reads again every hour.
 */
final readonly class DetailData
{
    /**
     * @param string                                                     $externalId  the listing, as ListingData::$externalId
     * @param ?string                                                    $description the site's text as it is, trimmed; null when empty
     * @param list<string>                                               $photos      https URLs in the site's order, the cover first
     * @param list<array{label: string, values: non-empty-list<string>}> $attributes  the flat's attributes as the site states them, in the
     *                                                                                site's order, without the ones that a column shows
     * @param ?float                                                     $floor       the scale of ListingData; with $floorTo or not at all
     * @param ?float                                                     $lat         with $lon and $precision or not at all, in Croatia
     * @param ?\DateTimeImmutable                                        $publishedAt first publication, only when the detail really has it
     * @param bool                                                       $gone        the site answered in a recognized way that the ad is not published
     */
    // @phpstan-ignore shipmonk.deadMethod (the adapters create it, units U2, U5 and U6 of docs/plans/detail-plan.md)
    public function __construct(
        public string $externalId,
        public ?string $description = null,
        public array $photos = [],
        public array $attributes = [],
        public ?float $rooms = null,
        public ?float $floor = null,
        public ?float $floorTo = null,
        public ?float $lat = null,
        public ?float $lon = null,
        public ?LocationPrecision $precision = null,
        public ?\DateTimeImmutable $publishedAt = null,
        public bool $gone = false,
    ) {
        ListingData::checkFlat($rooms, $floor, $floorTo, $lat, $lon, $precision);
        foreach ($photos as $photo) {
            if (!str_starts_with($photo, 'https://')) {
                throw new \InvalidArgumentException('A photo is an https URL.');
            }
        }
    }
}
