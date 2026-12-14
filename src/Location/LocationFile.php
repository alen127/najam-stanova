<?php

declare(strict_types=1);

namespace App\Location;

use Symfony\Component\JsonStreamer\Attribute\JsonStreamable;

/** A file of data/locations/, which its README.md describes. */
#[JsonStreamable]
final class LocationFile
{
    /** @var array<string, SiteCity> by the value of their Source */
    public array $sites;
    /** @var list<OsmElement> */
    public array $elements;
}
