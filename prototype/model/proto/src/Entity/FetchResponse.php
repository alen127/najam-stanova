<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One HTTP response of a run, stored before anyone parses it. The body is a file that ResponseArchive finds by
 * the site, the day of fetchedAt and bodySha256. The row stays when the body is purged.
 */
#[ORM\Entity]
class FetchResponse
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    /** The time the listings in this response were seen, in UTC and whole seconds, as the database keeps it. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
    public private(set) \DateTimeImmutable $fetchedAt;

    /** Null until a parser has tried, also after a crash between storing and parsing. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $parsedAt = null;

    /** Null when the last try read every listing. Otherwise what failed: the whole response, or some of its listings. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public private(set) ?string $parseError = null;

    /** When retention removed the body. The response can then not be parsed again. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $purgedAt = null;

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
        // UTC first: the day in the path of the body must be the same before the row is saved and after it is read.
        $this->fetchedAt = new \DateTimeImmutable('@'.$fetchedAt->getTimestamp());
    }

    /**
     * Was this response fetched before the other? Two responses of one second are told apart by their ids,
     * which the database gives in the order of storing.
     */
    public function isBefore(self $other): bool
    {
        return [$this->fetchedAt->getTimestamp(), $this->id] < [$other->fetchedAt->getTimestamp(), $other->id];
    }

    public function parsed(\DateTimeImmutable $now, ?string $error): void
    {
        $this->parsedAt = $now;
        $this->parseError = $error;
    }

    public function purged(\DateTimeImmutable $now): void
    {
        $this->purgedAt = $now;
    }
}
