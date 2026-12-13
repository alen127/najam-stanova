<?php

declare(strict_types=1);

namespace App\Source;

final readonly class ParsedPage
{
    /**
     * @param list<ListingData> $items   in the order of the page
     * @param bool              $last    the site has no page after this one
     * @param list<string>      $skipped one line for every listing of the page that could not be read
     */
    public function __construct(
        public array $items,
        public bool $last,
        public array $skipped = [],
    ) {
    }
}
