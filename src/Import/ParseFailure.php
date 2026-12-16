<?php

declare(strict_types=1);

namespace App\Import;

final readonly class ParseFailure
{
    public function __construct(
        public string $error,
    ) {
    }
}
