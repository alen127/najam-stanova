<?php

declare(strict_types=1);

namespace App\Scraper\Index\Json;

use Symfony\Component\JsonStreamer\Attribute\JsonStreamable;

/** The schema of the site's form for flats for rent, data.category of a detail: the labels and the meaning of the values. */
#[JsonStreamable(asList: false)]
final class Form
{
    /** @var list<FormAttribute> the fields shown above the groups */
    public array $section;
    /** @var list<FormGroup> */
    public array $groups;
}
