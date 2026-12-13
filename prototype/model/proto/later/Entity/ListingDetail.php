<?php

declare(strict_types=1);

namespace App\Later\Entity;

use App\Entity\Listing;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The detail fetch: what only the page of one listing has. The columns here are examples.
 * The response of a detail is archived like a list page, and `parse()` knows it by its URL.
 */
#[ORM\Entity]
class ListingDetail
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $description = null;

    #[ORM\Column(nullable: true)]
    public ?int $floorsTotal = null;

    public function __construct(
        #[ORM\OneToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'listing_detail_listing')]
        public private(set) Listing $listing,
        /** When the response with this detail was fetched. */
        #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
        public private(set) \DateTimeImmutable $fetchedAt,
    ) {
    }
}
