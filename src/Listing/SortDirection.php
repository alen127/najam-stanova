<?php

declare(strict_types=1);

namespace App\Listing;

enum SortDirection: string
{
    case Asc = 'asc';
    case Desc = 'desc';

    public function reverse(): self
    {
        return self::Asc === $this ? self::Desc : self::Asc;
    }

    public function native(): \SortDirection
    {
        return self::Asc === $this ? \SortDirection::Ascending : \SortDirection::Descending;
    }
}
