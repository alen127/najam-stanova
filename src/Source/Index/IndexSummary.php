<?php

declare(strict_types=1);

namespace App\Source\Index;

final class IndexSummary
{
    /** In square metres. */
    public ?float $area;
    /** 0 is a studio, 5 is five or more. */
    public ?float $numberOfRooms;
}
