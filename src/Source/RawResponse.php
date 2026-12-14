<?php

declare(strict_types=1);

namespace App\Source;

final readonly class RawResponse
{
    /**
     * @param array<string, list<string>> $headers
     * @param ?self                       $redirectedFrom the response that sent the adapter to this URL, such as Index's
     *                                                    SingleFetchRedirect. The archive keeps it too, before this one.
     */
    public function __construct(
        public string $url,
        public int $status,
        public array $headers,
        public string $body,
        public ?self $redirectedFrom = null,
    ) {
    }
}
