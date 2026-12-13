<?php

declare(strict_types=1);

namespace App\Later\Entity;

use App\Entity\FetchResponse;
use App\Entity\Listing;
use App\Entity\LocationPrecision;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The enrichment stage: what the page of one listing says. One row per listing, written only by the detail
 * fetch. The list never writes here and the detail never writes `listing`: the view `listing_effective` is the
 * one place that says which of the two a reader gets for a field.
 */
#[ORM\Entity]
class ListingDetail
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    /** The site's structured values. They win over what the list gives, which for Njuškalo is a guess from the title. */
    #[ORM\Column(nullable: true)]
    public ?float $rooms = null;

    #[ORM\Column(nullable: true)]
    public ?float $floor = null;

    #[ORM\Column(nullable: true)]
    public ?float $floorTo = null;

    #[ORM\Column(nullable: true)]
    public ?float $lat = null;

    #[ORM\Column(nullable: true)]
    public ?float $lon = null;

    #[ORM\Column(length: 16, nullable: true, enumType: LocationPrecision::class)]
    public ?LocationPrecision $locationPrecision = null;

    /** The first publication, where the detail has it and the list does not (Index after a renewal). */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $publishedAt = null;

    /** What only the detail has. Examples: the real list is decided when the screen that shows them is. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $description = null;

    #[ORM\Column(nullable: true)]
    public ?int $floorsTotal = null;

    public function __construct(
        #[ORM\OneToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'listing_detail_listing')]
        public private(set) Listing $listing,
        /** The last detail response of the listing. The order of details is its own: it is not the order of the list. */
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'listing_detail_response')]
        public private(set) FetchResponse $response,
    ) {
    }
}
