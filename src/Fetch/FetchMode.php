<?php

declare(strict_types=1);

namespace App\Fetch;

enum FetchMode: string
{
    case Newest = 'newest';
    case Detail = 'detail';
}
