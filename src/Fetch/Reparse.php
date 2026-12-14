<?php

declare(strict_types=1);

namespace App\Fetch;

enum Reparse
{
    case Pending;
    case Failed;
    case All;
}
