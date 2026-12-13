<?php

declare(strict_types=1);

namespace App\Source\Oglasnik;

final class OglasnikUser
{
    /** "privatni korisnik" for a private seller, "trgovina" or "tvrtka" for a business. */
    public string $type;
}
