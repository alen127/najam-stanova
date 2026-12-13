<?php

declare(strict_types=1);

namespace App\Source\Oglasnik;

/** A place, such as "Hrvatska", "Grad Zagreb" or "Malešnica". */
final class OglasnikLocation
{
    /** The id that the place filter of the list URL takes. */
    public int $id;
    public string $name;
}
