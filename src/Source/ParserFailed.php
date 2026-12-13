<?php

declare(strict_types=1);

namespace App\Source;

/** The parser could not read a response. The error is on the response, and the listings are untouched. */
final readonly class ParserFailed
{
    public function __construct(
        public string $error,
    ) {
    }
}
