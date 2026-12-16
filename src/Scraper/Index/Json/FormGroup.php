<?php

declare(strict_types=1);

namespace App\Scraper\Index\Json;

final class FormGroup
{
    public string $name;
    /** "ValueWithTitle", "ValueOnly" or "TextArea". Empty in a group of $attributeGroups. */
    public string $type = '';
    /** @var list<FormAttribute> */
    public array $attributes = [];
    /** @var list<FormGroup> of a ValueOnly group: each lists flags */
    public array $attributeGroups = [];
}
