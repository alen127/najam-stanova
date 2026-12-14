<?php

declare(strict_types=1);

namespace App\Source;

use App\Entity\LocationPrecision;

/**
 * One listing as a site shows it in its list, normalized. The site is not here: it is the site of the place
 * that was searched.
 */
final readonly class ListingData
{
    /**
     * @param list<PlaceRef>      $places           where the site puts the listing, below the place that was searched,
     *                                              from broad to narrow. Empty: the site names nothing narrower.
     * @param ?int                $previousPriceEur a price before the current one, when the site itself reports it
     * @param ?float              $rooms            0 is a studio, 5 means five or more
     * @param ?float              $floor            the lowest floor it can be, on the scale of Labels::FLOORS
     * @param ?\DateTimeImmutable $publishedAt      first publication on the site, when the list gives it
     * @param \DateTimeImmutable  $bumpedAt         the time the site sorts "newest" by: the last renewal, or the publication
     * @param bool                $promoted         shown out of order because the seller paid; never ends the paging
     */
    public function __construct(
        public string $externalId,
        public string $url,
        public string $title,
        public array $places,
        public ?int $priceEur,
        public ?int $previousPriceEur,
        public ?float $areaM2,
        public ?float $rooms,
        public ?float $floor,
        public ?float $floorTo,
        public ?float $lat,
        public ?float $lon,
        public ?LocationPrecision $precision,
        public bool $privateSeller,
        public ?string $photoUrl,
        public ?\DateTimeImmutable $publishedAt,
        public \DateTimeImmutable $bumpedAt,
        public bool $promoted,
    ) {
        self::checkFlat($rooms, $floor, $floorTo, $lat, $lon, $precision);
        if ('' === $externalId || !str_starts_with($url, 'https://') || '' === $title) {
            throw new \InvalidArgumentException('A listing needs an id, an https URL and a title.');
        }
        // The sites use 0 and 1 where a seller left a required number empty.
        if (null !== $priceEur && $priceEur < 2 || null !== $previousPriceEur && $previousPriceEur < 2 || null !== $areaM2 && $areaM2 <= 1.0) {
            throw new \InvalidArgumentException('A placeholder price or area must be null.');
        }
    }

    /** The rules of the flat's values that a list and a detail share. */
    public static function checkFlat(?float $rooms, ?float $floor, ?float $floorTo, ?float $lat, ?float $lon, ?LocationPrecision $precision): void
    {
        if ((null === $lat) !== (null === $lon) || (null === $lat) !== (null === $precision) || null !== $lat && null !== $lon && !self::isInCroatia($lat, $lon)) {
            throw new \InvalidArgumentException('A point is a latitude, a longitude and a precision, in Croatia. A placeholder such as (1, 1) must be null.');
        }
        if (null !== $rooms && ($rooms < 0.0 || 0.0 !== fmod($rooms, 0.5))) {
            throw new \InvalidArgumentException('Rooms are off the scale.');
        }
        if ((null === $floor) !== (null === $floorTo) || null !== $floor && ($floor < -1.0 || $floorTo < $floor)) {
            throw new \InvalidArgumentException('A floor is a range: both ends or none, from -1 up.');
        }
    }

    /** The box around Croatia. The sites put a point such as (1, 1) where the seller gave none. */
    public static function isInCroatia(float $lat, float $lon): bool
    {
        return $lat > 42.0 && $lat < 47.0 && $lon > 13.0 && $lon < 20.0;
    }
}
