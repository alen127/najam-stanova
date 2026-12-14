<?php

declare(strict_types=1);

namespace App\Fetch;

enum FetchMode: string
{
    /** From page 1 down to the watermark. */
    case Newest = 'newest';
    case Detail = 'detail';
}
