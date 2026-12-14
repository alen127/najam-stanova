<?php

declare(strict_types=1);

namespace App\Source\Njuskalo\Detail;

use Symfony\Component\JsonStreamer\Attribute\JsonStreamable;

/**
 * A JSON:API document of the app's classified-page: the fields the adapter reads, and no field of a person.
 * A key that is missing leaves its property uninitialized, and reading it throws.
 */
#[JsonStreamable(asList: false)]
final class Document
{
    public ApiResource $data;
    /** @var list<ApiResource> the display elements of the screen, from top to bottom, and what they point to */
    public array $included;
}
