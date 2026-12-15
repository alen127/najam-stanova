<?php

declare(strict_types=1);

namespace App\Fetch;

final readonly class ParseFailure
{
    public function __construct(
        public string $error,
    ) {
    }
}
