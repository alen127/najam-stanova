<?php

declare(strict_types=1);

namespace App\Scraper\Njuskalo\Json;

/** The relations the adapter follows. A relation is {"data": ...}. */
final class DetailRelationships
{
    /** @var array<string, ResourceId> of a "key-value-display-element" */
    public array $key;
    /** @var array<string, ResourceId> */
    public array $value;
    /** @var array<string, list<ResourceId>> of a "media-gallery-display-element" */
    public array $mediaItems;
}
