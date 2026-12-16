<?php

declare(strict_types=1);

namespace App\Scraper\Index\Json;

final class FormAttribute
{
    /** The key of the value in the ad. */
    public string $field;
    public string $title = '';
    public string $type = '';
    public string $unit = '';
    /** @var list<FormOption> */
    public array $options = [];
}
