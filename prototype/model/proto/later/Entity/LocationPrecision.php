<?php

declare(strict_types=1);

namespace App\Later\Entity;

/** How far the point of a listing can be trusted. No point at all: the listing counts in the bubble of its location. */
enum LocationPrecision: string
{
    case Exact = 'exact';
    case Approximate = 'approximate';
}
