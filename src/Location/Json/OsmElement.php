<?php

declare(strict_types=1);

namespace App\Location\Json;

/** An element of the Overpass JSON format, with only the tags that the seed reads. */
final class OsmElement
{
    /** "node" or "relation". */
    public string $type;
    public int $id;
    /** @var array<string, string> */
    public array $tags;
}
