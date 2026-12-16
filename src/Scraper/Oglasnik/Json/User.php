<?php

declare(strict_types=1);

namespace App\Scraper\Oglasnik\Json;

final class User
{
    /** "privatni korisnik" for a private seller, "trgovina" or "tvrtka" for a business. */
    public string $type;
}
