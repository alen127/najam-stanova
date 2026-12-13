<?php

declare(strict_types=1);

namespace App\Repository;

/** A column that the table of listings sorts by, as the query parameter "sort" names it. */
enum ListingSort: string
{
    case FirstSeen = 'first_seen';
    case Price = 'price';
    case Area = 'area';
    case PricePerM2 = 'price_per_m2';
    case Rooms = 'rooms';
    case Floor = 'floor';

    /** The newest listings first, and the smallest of every other value. */
    public function defaultDirection(): SortDirection
    {
        return self::FirstSeen === $this ? SortDirection::Desc : SortDirection::Asc;
    }

    /**
     * @return array{string, string} the DQL value of listing "l" to sort by, and the DQL condition of a listing
     *                               that has no such value
     */
    public function dql(): array
    {
        return match ($this) {
            self::FirstSeen => ['l.firstSeenAt', 'l.firstSeenAt IS NULL'],
            self::Price => ['l.priceEur', 'l.priceEur IS NULL'],
            self::Area => ['l.areaM2', 'l.areaM2 IS NULL'],
            self::PricePerM2 => ['l.priceEur / l.areaM2', 'l.priceEur IS NULL OR l.areaM2 IS NULL'],
            self::Rooms => ['l.rooms', 'l.rooms IS NULL'],
            self::Floor => ['l.floor', 'l.floor IS NULL'],
        };
    }
}
