<?php

declare(strict_types=1);

namespace App\Fetch;

enum ReparseScope
{
    case Pending;
    case Failed;
    case All;
}
