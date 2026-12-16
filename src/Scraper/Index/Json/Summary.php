<?php

declare(strict_types=1);

namespace App\Scraper\Index\Json;

final class Summary
{
    /** In square metres. */
    public ?float $area;
    /** 0 is a studio, 5 is five or more. */
    public ?float $numberOfRooms;
}
