<?php

declare(strict_types=1);

namespace App\Entity;

use App\Source\ListingData;
use App\Source\Source;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** One ad on one site. A renewed ad is the same Listing; the same flat on two sites is two Listings. */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['source', 'external_id'])]
class Listing
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(length: 16, enumType: Source::class)]
    public private(set) Source $source;

    /** The site's identity of the listing, the same after a renewal. For Index this is `code`, the number in the URL. */
    #[ORM\Column]
    public private(set) string $externalId;

    /**
     * The narrowest place the site names for the listing: at least the place that was searched. Our location of
     * the listing is the location of that place, so mapping a place moves its listings without touching them.
     */
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'listing_place')]
    public private(set) SourcePlace $place;

    #[ORM\Column(type: Types::TEXT)]
    public private(set) string $url;

    #[ORM\Column]
    public private(set) string $title;

    #[ORM\Column(nullable: true)]
    public private(set) ?int $priceEur;

    /** Set together with priceChangedAt when we see the price change. Set alone when the site reports an earlier price. */
    #[ORM\Column(nullable: true)]
    public private(set) ?int $previousPriceEur;

    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $priceChangedAt = null;

    #[ORM\Column(nullable: true)]
    public private(set) ?float $areaM2;

    #[ORM\Column(nullable: true)]
    public private(set) ?float $rooms;

    /** The lowest floor it can be, on the scale of Labels::FLOORS: -1 basement, 0 ground floor, n the n-th floor, 100 and above the attics. */
    #[ORM\Column(nullable: true)]
    public private(set) ?float $floor;

    /** The highest floor it can be. The same as $floor, except when the site gives a range such as "6. - 10. kat". */
    #[ORM\Column(nullable: true)]
    public private(set) ?float $floorTo;

    #[ORM\Column]
    public private(set) bool $privateSeller;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public private(set) ?string $photoUrl;

    /** The site's: first publication. Null when the list does not give it. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $publishedAt;

    /** The site's: the time it sorts "newest" by. Moves on every renewal. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
    public private(set) \DateTimeImmutable $bumpedAt;

    /** Ours: when the first response with this listing was fetched. A renewal does not change it. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
    public private(set) \DateTimeImmutable $firstSeenAt;

    /** Ours: when the last response with this listing was fetched. The columns above describe that response. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
    public private(set) \DateTimeImmutable $lastSeenAt;

    /** The first response that has the listing. $at is when that response was fetched, not when it is parsed. */
    public function __construct(SourcePlace $place, ListingData $data, \DateTimeImmutable $at)
    {
        $this->source = $place->source;
        $this->externalId = $data->externalId;
        $this->priceEur = $data->priceEur;
        $this->previousPriceEur = $data->previousPriceEur === $data->priceEur ? null : $data->previousPriceEur;
        $this->publishedAt = $data->publishedAt;
        $this->firstSeenAt = $at;
        $this->describe($place, $data, $at);
    }

    /**
     * Any other response that has the listing, in any order and any number of times.
     * A response fetched after lastSeenAt is news: it can change the price. The response of lastSeenAt, parsed
     * again, only refreshes the columns. An older response can only move firstSeenAt and publishedAt back.
     */
    public function observe(SourcePlace $place, ListingData $data, \DateTimeImmutable $at): void
    {
        // Index gives the first publication only until the first renewal, so the earliest known date is kept.
        if (null !== $data->publishedAt && (null === $this->publishedAt || $data->publishedAt < $this->publishedAt)) {
            $this->publishedAt = $data->publishedAt;
        }
        if ($at < $this->firstSeenAt) {
            $this->firstSeenAt = $at;
        }
        if ($at < $this->lastSeenAt) {
            return;
        }
        if ($at > $this->lastSeenAt && null !== $this->priceEur && null !== $data->priceEur && $this->priceEur !== $data->priceEur) {
            $this->previousPriceEur = $this->priceEur;
            $this->priceChangedAt = $at;
        }
        $this->priceEur = $data->priceEur;
        $this->describe($place, $data, $at);
    }

    public function priceDropped(): bool
    {
        return null !== $this->priceEur && null !== $this->previousPriceEur && $this->priceEur < $this->previousPriceEur;
    }

    private function describe(SourcePlace $place, ListingData $data, \DateTimeImmutable $at): void
    {
        $this->place = $place;
        $this->url = $data->url;
        $this->title = $data->title;
        $this->areaM2 = $data->areaM2;
        $this->rooms = $data->rooms;
        $this->floor = $data->floor;
        $this->floorTo = $data->floorTo;
        $this->privateSeller = $data->privateSeller;
        $this->photoUrl = $data->photoUrl;
        $this->bumpedAt = $data->bumpedAt;
        $this->lastSeenAt = $at;
    }
}
