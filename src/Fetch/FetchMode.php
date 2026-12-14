<?php

declare(strict_types=1);

namespace App\Fetch;

enum FetchMode: string
{
    /** From page 1 down to the watermark. */
    case Newest = 'newest';
    /** The details of the new listings of a place, at most one request per listing. Never moves the watermark. */
    case Detail = 'detail';
}
