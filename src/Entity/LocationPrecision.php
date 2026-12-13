<?php

declare(strict_types=1);

namespace App\Entity;

enum LocationPrecision: string
{
    case Exact = 'exact';
    case Approximate = 'approximate';
}
