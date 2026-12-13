<?php

declare(strict_types=1);

namespace App\Source\Oglasnik;

/** A detail of the flat. The value is text whatever its type: "32" for the area, "5. kat" for the floor. */
final class OglasnikParam
{
    /** Such as re_total_area, re_flat_room_number or re_floor_number. A group such as re_flat_extra repeats its slug. */
    public string $slug;
    public string $value;
}
