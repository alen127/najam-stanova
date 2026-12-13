<?php

declare(strict_types=1);

namespace App\Repository;

enum SortDirection: string
{
    case Asc = 'asc';
    case Desc = 'desc';

    public function reverse(): self
    {
        return self::Asc === $this ? self::Desc : self::Asc;
    }
}
