<?php

declare(strict_types=1);

namespace App\Listing;

use App\Entity\Listing;
use App\Entity\ListingDetail;
use App\Entity\LocationPrecision;
use App\Entity\PricePoint;

/** What the page of one listing gets: the list's row, the detail's row when there is one, the values of Effective, and the price history. */
final readonly class ListingView
{
    /** @param list<PricePoint> $prices oldest first, as PricePoint::sortKey() orders them */
    public function __construct(
        public Listing $listing,
        public ?ListingDetail $detail,
        public ?float $rooms,
        public ?float $floor,
        public ?float $floorTo,
        public ?float $lat,
        public ?float $lon,
        public ?LocationPrecision $locationPrecision,
        public ?\DateTimeImmutable $publishedAt,
        public array $prices,
    ) {
    }
}
