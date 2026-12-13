<?php

declare(strict_types=1);

namespace App\Later\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Dedupe: one flat that several listings advertise. A listing with no FlatListing row is a flat of its own. */
#[ORM\Entity]
class Flat
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;
}
