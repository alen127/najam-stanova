<?php

declare(strict_types=1);

namespace App\Scraper\Njuskalo\Json;

final class DetailResource
{
    public string $type;
    public string $id;
    public DetailResourceAttributes $attributes;
    public DetailRelationships $relationships;
}
