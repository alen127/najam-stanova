<?php

declare(strict_types=1);

namespace App\Source\Index;

use App\Source\PlaceRef;
use Symfony\Component\JsonStreamer\Attribute\JsonStreamable;

/**
 * An ad of Index's list, as the decoded turbo-stream gives it: the fields the adapter reads, of some fifty.
 * JsonStreamer fills the properties without a constructor. A property whose key is missing stays uninitialized,
 * and reading it throws.
 */
#[JsonStreamable(asList: false)]
final class Ad
{
    /** The number in the URL of the ad. The GUID `id` is another identity of the same ad. */
    public int $code;
    public string $title;
    /** The path below https://www.index.hr/oglasi. */
    public string $url;
    public string $countyId;
    public string $countyName;
    /** In Zagreb, the district. */
    public string $cityId;
    public string $cityName;
    public ?string $settlementId = null;
    public ?string $settlementName = null;
    /** In euros, for the period of $rentPriceType. 1 when the seller left it empty. */
    public float $price;
    public ?float $previousPrice;
    /** 1: a month. Another value is another period, such as a day. */
    public int $rentPriceType;
    public Summary $summary;
    public ?float $latitude;
    public ?float $longitude;
    public bool $isPreciseLocation;
    public bool $legalEntity;
    /** @var list<string> the photos, the cover first, as paths below /oglasi/api/image/direct/ */
    public array $images;
    /** The first publication, or the last renewal of an ad that is not promoted. */
    public \DateTimeImmutable $postedTime;
    public ?\DateTimeImmutable $renewalTime;
    /** Promoted ads lead the page, out of date order. */
    public bool $isPromoted;

    /** @return list<PlaceRef> */
    public function places(): array
    {
        $places = [new PlaceRef($this->countyId, $this->countyName), new PlaceRef($this->cityId, $this->cityName)];
        if (null !== $this->settlementId && null !== $this->settlementName) {
            $places[] = new PlaceRef($this->settlementId, $this->settlementName);
        }

        return $places;
    }
}
