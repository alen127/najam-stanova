<?php

declare(strict_types=1);

namespace App\Later\Entity;

use App\Entity\Listing;
use Doctrine\ORM\Mapping as ORM;

/**
 * Dedupe: a listing that the matcher put into a flat. A listing is in one flat at most.
 * The table has its own id: a primary key that is only `listing_id` would be rebuilt by every schema diff on SQLite.
 */
#[ORM\Entity]
class FlatListing
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'flat_listing_flat')]
        public private(set) Flat $flat,
        #[ORM\OneToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'flat_listing_listing')]
        public private(set) Listing $listing,
    ) {
    }
}
