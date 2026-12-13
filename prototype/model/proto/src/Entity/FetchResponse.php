<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One HTTP response of a run, stored before anyone parses it. The body is a file that ResponseArchive finds by
 * the site, the day of fetchedAt and bodySha256.
 */
#[ORM\Entity]
class FetchResponse
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    /** The time the listings in this response were seen. Whole seconds, because Listing compares with it. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
    public private(set) \DateTimeImmutable $fetchedAt;

    /** Null until a parser has tried, also after a crash between storing and parsing. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $parsedAt = null;

    /** Null when the last try read every listing. Otherwise what failed: the whole response, or some of its listings. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public private(set) ?string $parseError = null;

    /** @param array<string, list<string>> $headers */
    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'fetch_response_run')]
        public private(set) FetchRun $run,
        #[ORM\Column(type: Types::TEXT)]
        public private(set) string $url,
        #[ORM\Column]
        public private(set) int $status,
        #[ORM\Column(type: Types::JSON)]
        public private(set) array $headers,
        #[ORM\Column(length: 64)]
        public private(set) string $bodySha256,
        \DateTimeImmutable $fetchedAt,
    ) {
        $this->fetchedAt = $fetchedAt->setTime((int) $fetchedAt->format('G'), (int) $fetchedAt->format('i'), (int) $fetchedAt->format('s'));
    }

    public function parsed(\DateTimeImmutable $now, ?string $error): void
    {
        $this->parsedAt = $now;
        $this->parseError = $error;
    }
}
