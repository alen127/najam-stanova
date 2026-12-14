<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ListingDetailRepository;
use App\Source\DetailData;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * What the detail of a listing says, written only by the responses that carry a detail. Listing has no inverse
 * side: an inverse one-to-one is never lazy in Doctrine (prototype/effective/README.md, variant B).
 */
#[ORM\Entity(repositoryClass: ListingDetailRepository::class)]
class ListingDetail
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(nullable: true)]
    public private(set) ?float $rooms;

    /** The lowest floor it can be, on the scale of Labels::FLOORS. */
    #[ORM\Column(nullable: true)]
    public private(set) ?float $floor;

    #[ORM\Column(nullable: true)]
    public private(set) ?float $floorTo;

    #[ORM\Column(nullable: true)]
    public private(set) ?float $lat;

    #[ORM\Column(nullable: true)]
    public private(set) ?float $lon;

    #[ORM\Column(length: 16, nullable: true, enumType: LocationPrecision::class)]
    public private(set) ?LocationPrecision $locationPrecision;

    /** The site's: first publication. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $publishedAt;

    /** The response said that the ad is not published. */
    #[ORM\Column]
    public private(set) bool $gone;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public private(set) ?string $description;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    public private(set) array $photos;

    /** @var list<array{label: string, values: non-empty-list<string>}> */
    #[ORM\Column(type: Types::JSON)]
    public private(set) array $attributes;

    public function __construct(
        #[ORM\OneToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'listing_detail_listing')]
        public private(set) Listing $listing,
        DetailData $data,
        /** The response that the columns describe. Its fetchedAt is the time of the detail. */
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'listing_detail_response')]
        public private(set) FetchResponse $response,
    ) {
        $this->describe($data);
    }

    /**
     * A response that is not before $this->response replaces every column. An older one changes nothing, so
     * applying a response twice is the same as applying it once, in any order.
     */
    public function observe(DetailData $data, FetchResponse $response): void
    {
        if (!$response->isBefore($this->response)) {
            $this->response = $response;
            $this->describe($data);
        }
    }

    private function describe(DetailData $data): void
    {
        $this->rooms = $data->rooms;
        $this->floor = $data->floor;
        $this->floorTo = $data->floorTo;
        $this->lat = $data->lat;
        $this->lon = $data->lon;
        $this->locationPrecision = $data->precision;
        $this->publishedAt = $data->publishedAt;
        $this->gone = $data->gone;
        $this->description = $data->description;
        $this->photos = $data->photos;
        $this->attributes = $data->attributes;
    }
}
