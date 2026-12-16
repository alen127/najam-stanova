<?php

declare(strict_types=1);

namespace App\Scraper\Oglasnik\Json;

use Symfony\Component\JsonStreamer\Attribute\JsonStreamable;
use Symfony\Component\JsonStreamer\Attribute\StreamedName;

/**
 * The fields the adapter reads, of some thirty. A property whose key is missing stays uninitialized, and reading
 * it throws.
 */
#[JsonStreamable(asList: false)]
final class Ad
{
    public int $id;
    public string $title;
    /** The text, or "$<id>": a reference to a text row of the page, which holds a long text. */
    public string $description;
    /** @var list<Location> the whole path from the country down to the narrowest place the seller chose */
    public array $location;
    public Price $price;
    /** @var list<ParamGroup> */
    public array $details;
    /** @var list<Media> the photos, the cover first; empty when there is none */
    public array $media;
    public User $user;
    /** A Unix time: the last renewal, which "newest" sorts by. */
    #[StreamedName('sort_date')]
    public int $sortDate;
    /** "osnovni" for a plain ad. A paid one, "premium" or "istaknuti-online", leads the page. */
    public string $product;
}
