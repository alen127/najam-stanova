<?php

declare(strict_types=1);

namespace App\Later\Entity;

use App\Entity\Listing;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** The collage: every photo of a listing, in the site's order. `listing.photo_url` stays the cover. */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['listing_id', 'position'])]
class ListingPhoto
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'listing_photo_listing')]
        public private(set) Listing $listing,
        #[ORM\Column]
        public private(set) int $position,
        #[ORM\Column(type: Types::TEXT)]
        public private(set) string $url,
    ) {
    }
}
