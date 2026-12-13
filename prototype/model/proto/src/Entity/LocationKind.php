<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * County is a županija. City is a unit of local self-government (a grad or an općina), not a settlement.
 * A settlement inside a city (Sesvete in Zagreb, Stobreč in Split) is a district or a neighbourhood of it, so there
 * is no kind for settlements. A county, a city and a district have a boundary. A neighbourhood is a point.
 */
enum LocationKind: string
{
    case County = 'county';
    case City = 'city';
    case District = 'district';
    case Neighbourhood = 'neighbourhood';

    /** A parent is always of a broader kind than its child. Levels can be skipped. */
    public function isBroaderThan(self $other): bool
    {
        return array_search($this, self::cases(), true) < array_search($other, self::cases(), true);
    }
}
