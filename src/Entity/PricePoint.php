<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A price of a listing, at the first response in which we saw it after another price. A listing has one row
 * for every change, not for every sighting. Listing::price() is the only writer.
 */
#[ORM\Entity]
class PricePoint
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    /** Null for the one point that is not ours: an earlier price that the site itself reports (Index). */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $seenAt;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'prices'), ORM\JoinColumn(nullable: false, foreignKeyName: 'price_point_listing')]
        public private(set) Listing $listing,
        #[ORM\Column]
        public private(set) int $priceEur,
        #[ORM\ManyToOne, ORM\JoinColumn(foreignKeyName: 'price_point_response')]
        public private(set) ?FetchResponse $response,
    ) {
        $this->seenAt = $response?->fetchedAt;
    }

    /** Does this point come before that response, in the order the responses were fetched? */
    public function isBefore(FetchResponse $response): bool
    {
        return null === $this->response || $this->response->isBefore($response);
    }
}
