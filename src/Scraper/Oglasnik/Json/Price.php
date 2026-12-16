<?php

declare(strict_types=1);

namespace App\Scraper\Oglasnik\Json;

final class Price
{
    /** In euros. 0 or 1 when the seller left the price empty. */
    public int $value;
}
