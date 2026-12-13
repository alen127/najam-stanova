<?php

declare(strict_types=1);

namespace App\Later\Entity;

use App\Entity\Listing;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** "Novo za pregled": one decision of one user about one listing. */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['user_id', 'listing_id'])]
class ListingMark
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'listing_mark_user')]
        public private(set) User $user,
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'listing_mark_listing')]
        public private(set) Listing $listing,
        #[ORM\Column(length: 16, enumType: Mark::class)]
        public private(set) Mark $mark,
        #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
        public private(set) \DateTimeImmutable $markedAt,
    ) {
    }
}
