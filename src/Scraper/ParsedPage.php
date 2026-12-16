<?php

declare(strict_types=1);

namespace App\Scraper;

final readonly class ParsedPage
{
    /**
     * @param list<ListingData> $listings   in the order of the page
     * @param bool              $isLastPage the site has no page after this one
     * @param list<string>      $skipped    one line for every listing of the page that could not be read
     * @param list<DetailData>  $details    the details that the response carries: of its listings (Oglasnik), or of
     *                                      one listing (a detail response)
     */
    public function __construct(
        public array $listings,
        public bool $isLastPage,
        public array $skipped = [],
        public array $details = [],
    ) {
    }
}
