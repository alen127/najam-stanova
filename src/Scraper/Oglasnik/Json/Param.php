<?php

declare(strict_types=1);

namespace App\Scraper\Oglasnik\Json;

/** A detail of the flat. The value is text whatever its type: "32" for the area, "5. kat" for the floor. */
final class Param
{
    /** Such as re_total_area, re_flat_room_number or re_floor_number. A group such as re_flat_extra repeats its slug. */
    public string $slug;
    /** The label that the site shows, such as "Broj soba". */
    public string $name;
    public string $value;
    /** The value as the site shows it: "33 m²" for "33.25". Null for a value such as ",1", a second field of the form. */
    public ?string $formattedText;
    /** The type of the form field: NUMBER, DROPDOWN, CHECKBOX, CHECKBOXGROUP, DATE... */
    public string $typeId;
}
