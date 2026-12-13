<?php

declare(strict_types=1);

namespace App\Source;

/** An HTTP response as it came from a site. What fetchPage() returns, what the archive keeps, what parse() reads. */
final readonly class RawResponse
{
    /** @param array<string, list<string>> $headers */
    public function __construct(
        public string $url,
        public int $status,
        public array $headers,
        public string $body,
    ) {
    }
}
