<?php

declare(strict_types=1);

namespace App\Import;

enum ReparseScope
{
    case Pending;
    case Failed;
    case All;
}
