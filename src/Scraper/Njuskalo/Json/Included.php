<?php

declare(strict_types=1);

namespace App\Scraper\Njuskalo\Json;

/** A resource that an ad points to: an "ad-user", an "ad-image", an "ad-image-variation", a badge, a category. */
final class Included
{
    public string $type;
    public string $id;
    public IncludedAttributes $attributes;
    public Relationships $relationships;
}
