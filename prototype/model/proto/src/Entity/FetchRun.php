<?php

declare(strict_types=1);

namespace App\Entity;

use App\Source\RunOutcome;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** One attempt to fetch the newest listings of one place from one site. Rows are never changed after finish(). */
#[ORM\Entity]
class FetchRun
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column(length: 16, nullable: true, enumType: RunOutcome::class)]
    public private(set) ?RunOutcome $outcome = null;

    /** Why the run is Blocked or Failed. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public private(set) ?string $error = null;

    /**
     * The newest bumpedAt among the listings of this run that are not promoted. Set only when the paging came to
     * its end (CaughtUp, Exhausted, Capped). The next run stops when it reaches a listing older than this.
     */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $newestBumpedAt = null;

    public function __construct(
        /** The watched place whose listings the run asked for. */
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'fetch_run_place')]
        public private(set) SourcePlace $place,
        #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
        public private(set) \DateTimeImmutable $startedAt,
    ) {
    }

    public function finish(RunOutcome $outcome, \DateTimeImmutable $now, ?\DateTimeImmutable $newestBumpedAt = null, ?string $error = null): void
    {
        $this->outcome = $outcome;
        $this->finishedAt = $now;
        $this->newestBumpedAt = $newestBumpedAt;
        $this->error = $error;
    }
}
