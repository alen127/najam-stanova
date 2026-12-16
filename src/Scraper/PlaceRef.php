<?php

declare(strict_types=1);

namespace App\Scraper;

final readonly class PlaceRef
{
    public function __construct(
        public ?string $externalId,
        public string $name,
    ) {
        if ('' === $name || '' === $externalId) {
            throw new \InvalidArgumentException('A place needs a name, and an id is null or not empty.');
        }
    }
}
