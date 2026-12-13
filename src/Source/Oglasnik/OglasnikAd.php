<?php

declare(strict_types=1);

namespace App\Source\Oglasnik;

use Symfony\Component\JsonStreamer\Attribute\JsonStreamable;
use Symfony\Component\JsonStreamer\Attribute\StreamedName;

/**
 * An ad of Oglasnik's list, as the React data of the page gives it: the fields the adapter reads, of some thirty.
 * JsonStreamer fills the properties without a constructor. A property whose key is missing stays uninitialized,
 * and reading it throws.
 */
#[JsonStreamable(asList: false)]
final class OglasnikAd
{
    public int $id;
    public string $title;
    /** @var list<OglasnikLocation> the whole path from the country down to the narrowest place the seller chose */
    public array $location;
    public OglasnikPrice $price;
    /** @var list<OglasnikParamGroup> */
    public array $details;
    /** @var list<OglasnikMedia> the photos, the cover first; empty when there is none */
    public array $media;
    public OglasnikUser $user;
    /** A Unix time: the last renewal, which "newest" sorts by. */
    #[StreamedName('sort_date')]
    public int $sortDate;
    /** "osnovni" for a plain ad. A paid one, "premium" or "istaknuti-online", leads the page. */
    public string $product;
}
