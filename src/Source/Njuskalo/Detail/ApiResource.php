<?php

declare(strict_types=1);

namespace App\Source\Njuskalo\Detail;

final class ApiResource
{
    public string $type;
    public string $id;
    public ResourceAttributes $attributes;
    public Relationships $relationships;
}
