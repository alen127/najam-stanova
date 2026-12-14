<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\FetchResponseRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: FetchResponseRepository::class)]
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
        /** The external id of the listing whose detail was asked for. Null: a list page. */
        #[ORM\Column(nullable: true)]
        public private(set) ?string $detailOf = null,
    ) {
        $this->fetchedAt = new \DateTimeImmutable('@'.$fetchedAt->getTimestamp());
    }

    public function isBefore(self $other): bool
    {
        return $this->sortKey() < $other->sortKey();
    }

    /**
     * Two responses of one second are told apart by their ids, which the database gives in the order of storing.
     *
     * @return array{int, ?int}
     */
    public function sortKey(): array
    {
        return [$this->fetchedAt->getTimestamp(), $this->id];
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
