<?php

declare(strict_types=1);

namespace App\Scraper\Index\Json;

use Symfony\Component\JsonStreamer\Attribute\JsonStreamable;

#[JsonStreamable(asList: false)]
final class DetailAd
{
    public int $code;
    /** 1 on every sample, docs/sources/index.md. */
    public int $status;
    public ?string $description = null;
    /** @var list<string> the photos, the cover first, as paths below /oglasi/api/image/direct/ */
    public array $images;
    /** Missing when the seller left the floor empty. */
    public ?int $flatFloorPosition = null;
    /** The first publication, also of a renewed ad. */
    public \DateTimeImmutable $postedTime;
}
