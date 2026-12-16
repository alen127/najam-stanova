<?php

declare(strict_types=1);

namespace App\Scraper\Njuskalo\Json;

/**
 * The relations the adapter follows: an ad's user and mainImage, an image's browseVariation.
 * A relation is {"data": {"type": ..., "id": ...}}, and the API writes an empty one as [].
 */
final class Relationships
{
    /** @var array<string, ?ResourceId> */
    public array $user;
    /** @var array<string, ?ResourceId> */
    public array $mainImage;
    /** @var array<string, ?ResourceId> */
    public array $browseVariation;
}
