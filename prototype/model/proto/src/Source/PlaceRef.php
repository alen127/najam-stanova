<?php

declare(strict_types=1);

namespace App\Source;

/** How a site names a place in a listing: by its id when the list has one, and always by name. */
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
