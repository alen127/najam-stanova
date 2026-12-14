<?php

declare(strict_types=1);

namespace App\Source;

final readonly class ParserFailed
{
    public function __construct(
        public string $error,
    ) {
    }
}
