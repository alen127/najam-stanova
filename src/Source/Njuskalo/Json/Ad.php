<?php

declare(strict_types=1);

namespace App\Source\Njuskalo\Json;

final class Ad
{
    public string $id;
    public AdAttributes $attributes;
    public Relationships $relationships;
}
