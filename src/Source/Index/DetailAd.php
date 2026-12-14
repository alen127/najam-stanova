<?php

declare(strict_types=1);

namespace App\Source\Index;

use Symfony\Component\JsonStreamer\Attribute\JsonStreamable;

/** The fields of the ad in a detail that are not read from the form schema. */
#[JsonStreamable(asList: false)]
final class DetailAd
{
    public int $code;
    public ?string $description = null;
    /** @var list<string> the photos, the cover first, as paths below /oglasi/api/image/direct/ */
    public array $images;
    /** Missing when the seller left the floor empty. */
    public ?int $flatFloorPosition = null;
    /** The first publication, also of a renewed ad. */
    public \DateTimeImmutable $postedTime;
}
