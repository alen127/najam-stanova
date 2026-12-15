<?php

declare(strict_types=1);

namespace App\Location\Json;

final class SiteCity
{
    /** Null when the site has no county above the city. */
    public ?SitePlace $county = null;
    public SitePlace $city;
    public bool $watched;
}
