<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\FetchRunRepository;
use App\Source\FetchMode;
use App\Source\RunOutcome;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** One attempt to fetch pages of one place from one site. Rows are never changed after finish(). */
#[ORM\Entity(repositoryClass: FetchRunRepository::class)]
class FetchRun
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    /** The last page that was fetched. Null: none. The next reconcile run goes on from here. */
    #[ORM\Column(nullable: true)]
    public private(set) ?int $toPage = null;

    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column(length: 16, nullable: true, enumType: RunOutcome::class)]
    public private(set) ?RunOutcome $outcome = null;

    /** Why the run is Blocked or Failed: the first thing that went wrong, as it was thrown. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public private(set) ?string $error = null;

    /**
     * The watermark: the newest bumpedAt among the listings of this run that are not promoted. Null unless the
     * run was in the Newest mode and its outcome says that nothing between the old watermark and that listing
     * was left out (RunOutcome::movesWatermark()). The next run stops at a listing older than the newest
     * watermark of its place.
     */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $newestBumpedAt = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'fetch_run_place')]
        public private(set) SourcePlace $place,
        #[ORM\Column(length: 16, enumType: FetchMode::class)]
        public private(set) FetchMode $mode,
        /** The first page of the run: 1 in the Newest mode. */
        #[ORM\Column]
        public private(set) int $fromPage,
        #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
        public private(set) \DateTimeImmutable $startedAt,
    ) {
    }

    public function finish(RunOutcome $outcome, \DateTimeImmutable $now, ?int $toPage, ?\DateTimeImmutable $newestBumpedAt = null, ?string $error = null): void
    {
        $this->outcome = $outcome;
        $this->finishedAt = $now;
        $this->toPage = $toPage;
        $this->newestBumpedAt = FetchMode::Newest === $this->mode && $outcome->movesWatermark() ? $newestBumpedAt : null;
        $this->error = $error;
    }
}
