<?php

declare(strict_types=1);

namespace App\Scraper;

final readonly class RawResponse
{
    /** @param array<string, list<string>> $headers */
    public function __construct(
        public string $url,
        public int $status,
        public array $headers,
        public string $body,
        public ?self $redirectedFrom = null,
    ) {
    }
}
