<?php

declare(strict_types=1);

namespace App\Source\Njuskalo;

/** A resource that an ad points to: an "ad-user", an "ad-image", an "ad-image-variation", a badge, a category. */
final class NjuskaloIncluded
{
    public string $type;
    public string $id;
    public NjuskaloIncludedAttributes $attributes;
    public NjuskaloRelationships $relationships;
}
