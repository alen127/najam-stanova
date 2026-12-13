<?php

declare(strict_types=1);

namespace App\Entity;

use App\Source\ListingData;
use App\Source\Source;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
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

    /**
     * The price before the current one, and when we first saw the current one. Both are read off $prices and
     * kept here for the table, which marks and sorts by them. priceChangedAt is null when the earlier price
     * is only what the site reports, not what we saw.
     */
    #[ORM\Column(nullable: true)]
    public private(set) ?int $previousPriceEur = null;

    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $priceChangedAt = null;

    /**
     * Every price we saw, at the response that first had it after another price: the changes, not the sightings.
     *
     * @var Collection<int, PricePoint>
     */
    #[ORM\OneToMany(targetEntity: PricePoint::class, mappedBy: 'listing', cascade: ['persist'], orphanRemoval: true)]
    private Collection $prices;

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

    /** The point of the flat as the list gives it, with $lon and $locationPrecision or not at all. */
    #[ORM\Column(nullable: true)]
    public private(set) ?float $lat;

    #[ORM\Column(nullable: true)]
    public private(set) ?float $lon;

    #[ORM\Column(length: 16, nullable: true, enumType: LocationPrecision::class)]
    public private(set) ?LocationPrecision $locationPrecision;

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

    /** Ours: when the last response with this listing was fetched. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
    public private(set) \DateTimeImmutable $lastSeenAt;

    /**
     * The last response with this listing: the columns above describe it. Responses are ordered by fetchedAt and
     * then by id, so two responses of the same second are still one before the other.
     */
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'listing_last_response')]
    public private(set) FetchResponse $lastResponse;

    /** The first response that has the listing. Its times are those of the response, not of the parsing. */
    public function __construct(SourcePlace $place, ListingData $data, FetchResponse $response)
    {
        $this->source = $place->source;
        $this->externalId = $data->externalId;
        $this->publishedAt = $data->publishedAt;
        $this->firstSeenAt = $response->fetchedAt;
        $this->lastResponse = $response;
        $this->prices = new ArrayCollection();
        if (null !== $data->previousPriceEur && $data->previousPriceEur !== $data->priceEur) {
            $this->prices->add(new PricePoint($this, $data->previousPriceEur, null));
        }
        $this->describe($place, $data, $response);
        $this->price($data->priceEur, $response);
    }

    /**
     * Any other response that has the listing. Applying the same response twice is the same as applying it once.
     * A response after $lastResponse is news. $lastResponse itself, parsed again, refreshes the columns.
     * An older response puts its price into the history and can move firstSeenAt and publishedAt back, no more.
     */
    public function observe(SourcePlace $place, ListingData $data, FetchResponse $response): void
    {
        // Index gives the first publication only until the first renewal, so the earliest known date is kept.
        if (null !== $data->publishedAt && (null === $this->publishedAt || $data->publishedAt < $this->publishedAt)) {
            $this->publishedAt = $data->publishedAt;
        }
        if ($response->fetchedAt < $this->firstSeenAt) {
            $this->firstSeenAt = $response->fetchedAt;
        }
        if (!$response->isBefore($this->lastResponse)) {
            $this->describe($place, $data, $response);
        }
        $this->price($data->priceEur, $response);
    }

    public function priceDropped(): bool
    {
        return null !== $this->priceEur && null !== $this->previousPriceEur && $this->priceEur < $this->previousPriceEur;
    }

    private function describe(SourcePlace $place, ListingData $data, FetchResponse $response): void
    {
        $this->place = $place;
        $this->url = $data->url;
        $this->title = $data->title;
        $this->priceEur = $data->priceEur;
        $this->areaM2 = $data->areaM2;
        $this->rooms = $data->rooms;
        $this->floor = $data->floor;
        $this->floorTo = $data->floorTo;
        $this->lat = $data->lat;
        $this->lon = $data->lon;
        $this->locationPrecision = $data->precision;
        $this->privateSeller = $data->privateSeller;
        $this->photoUrl = $data->photoUrl;
        $this->bumpedAt = $data->bumpedAt;
        $this->lastSeenAt = $response->fetchedAt;
        $this->lastResponse = $response;
    }

    /**
     * Puts what one response says about the price into $prices, wherever that response falls in the order, and
     * reads the pair for the table off the result. A hidden price (null) is not a price: it adds nothing.
     */
    private function price(?int $price, FetchResponse $response): void
    {
        $own = $this->prices->findFirst(static fn (int $i, PricePoint $point): bool => $point->response === $response);
        if ($own?->priceEur !== $price) {
            // A response says one thing. Parsed again with another result, what it said before goes.
            null === $own || $this->prices->removeElement($own);
            $points = $this->ordered();
            $before = $after = null;
            foreach ($points as $point) {
                $point->isBefore($response) ? $before = $point : $after ??= $point;
            }
            if (null !== $price && $before?->priceEur !== $price) {
                $this->prices->add(new PricePoint($this, $price, $response));
                if (null === $after && $response->isBefore($this->lastResponse) && null !== $this->priceEur && $this->priceEur !== $price) {
                    // A late response with a price between two sightings of the current one: the current price
                    // came back at a response we cannot name any more, so it is dated at the last one.
                    $this->prices->add(new PricePoint($this, $this->priceEur, $this->lastResponse));
                }
            }
            // Two points in a row with one price are one price: the later point goes.
            $last = null;
            foreach ($this->ordered() as $point) {
                $point->priceEur === $last?->priceEur ? $this->prices->removeElement($point) : $last = $point;
            }
        }
        $points = $this->ordered();
        [$previous, $current] = [$points[\count($points) - 2] ?? null, $points[\count($points) - 1] ?? null];
        $this->previousPriceEur = $previous?->priceEur;
        $this->priceChangedAt = null === $previous?->seenAt ? null : $current?->seenAt;
    }

    /** @return list<PricePoint> in the order of their responses; the site's own earlier price comes first */
    private function ordered(): array
    {
        $points = $this->prices->toArray();
        usort($points, static fn (PricePoint $a, PricePoint $b): int => null === $b->response ? 1 : ($a->isBefore($b->response) ? -1 : 1));

        return $points;
    }
}
