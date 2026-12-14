<?php

declare(strict_types=1);

namespace App\Source\Njuskalo;

/**
 * The relations the adapter follows: an ad's user and mainImage, an image's browseVariation.
 * A relation is {"data": {"type": ..., "id": ...}}, and the API writes an empty one as [].
 */
final class NjuskaloRelationships
{
    /** @var array<string, ?NjuskaloResourceId> */
    public array $user;
    /** @var array<string, ?NjuskaloResourceId> */
    public array $mainImage;
    /** @var array<string, ?NjuskaloResourceId> */
    public array $browseVariation;
}
