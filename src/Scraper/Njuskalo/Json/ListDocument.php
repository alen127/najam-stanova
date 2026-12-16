<?php

declare(strict_types=1);

namespace App\Scraper\Njuskalo\Json;

use Symfony\Component\JsonStreamer\Attribute\JsonStreamable;

/**
 * A JSON:API document of the app's ad-browse: the fields the adapter reads. JsonStreamer reads the whole page at
 * once, so a field of another type fails the page, not one ad. A key that is missing leaves its property
 * uninitialized, and reading it throws.
 */
#[JsonStreamable(asList: false)]
final class ListDocument
{
    /** @var list<Ad> newest first */
    public array $data;
    /** @var list<Included> the users, images and image variations that the ads point to */
    public array $included;
    public Links $links;
}
