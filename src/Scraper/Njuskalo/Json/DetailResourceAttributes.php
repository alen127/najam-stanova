<?php

declare(strict_types=1);

namespace App\Scraper\Njuskalo\Json;

/** The attributes of every type of resource that the adapter reads, each set on its own type only. */
final class DetailResourceAttributes
{
    /** Of the "classified-page": active, inactive, sold or deleted. */
    public string $state;
    /** Of a "text-display-element". */
    public ?string $label;
    /** Of a "key-value-display-element": "full" for one value, "vertical" for lines that start with "• ". */
    public string $contentMode;
    /** Of a "mediaItem". */
    public string $mediaType;
    public string $href;
    /** Of a "map-classified-list-item". */
    public Coordinates $coordinates;
    public bool $isApproximateLocationOnMap;
}
