<?php

declare(strict_types=1);

namespace App\Scraper\Njuskalo\Json;

/** The attributes of every type of included resource, each set on its own type only. */
final class IncludedAttributes
{
    /** Of an "ad-user": a private person, not an agency or a business. */
    public bool $isAdOwnerResidentialSeller;
    /** Of an "ad-image-variation". */
    public string $url;
}
