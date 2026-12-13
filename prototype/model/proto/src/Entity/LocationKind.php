<?php

declare(strict_types=1);

namespace App\Entity;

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
