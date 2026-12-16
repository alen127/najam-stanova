<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\FetchResponse;
use App\Entity\FetchRun;
use App\Entity\SourcePlace;
use App\Fetch\FetchMode;
use App\Fetch\RunOutcome;
use App\Scraper\Source;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<FetchRun> */
final class FetchRunRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FetchRun::class);
    }

    public function findWatermark(SourcePlace $place): ?\DateTimeImmutable
    {
        $newest = $this->createQueryBuilder('r')
            ->select('MAX(r.newestBumpedAt)')
            ->where('r.place = :place')
            ->setParameter('place', $place)
            ->getQuery()
            ->getSingleScalarResult();

        return null === $newest ? null : new \DateTimeImmutable((string) $newest, new \DateTimeZone('UTC'));
    }

    /**
     * Each capped run left the listings between the page limit and the watermark unread. More than one in a row
     * means that the limit is too low for what the site publishes between two runs.
     */
    private function countCappedInARow(SourcePlace $place): int
    {
        /** @var list<string> $outcomes */
        $outcomes = $this->createQueryBuilder('r')
            ->select('r.outcome')
            ->where('r.place = :place')
            ->andWhere('r.mode = :newest')
            ->andWhere('r.outcome IS NOT NULL')
            ->orderBy('r.id', \SortDirection::Descending)
            ->setParameter('place', $place)
            ->setParameter('newest', FetchMode::Newest)
            ->setMaxResults(100)
            ->getQuery()
            ->getSingleColumnResult();
        $capped = 0;
        // getSingleColumnResult() does not hydrate enums: each outcome is its text.
        foreach ($outcomes as $outcome) {
            $outcome = RunOutcome::from($outcome);
            if (RunOutcome::Capped === $outcome) {
                ++$capped;
            } elseif ($outcome->movesWatermark()) {
                break;
            }
        }

        return $capped;
    }

    public function pageLimitFor(SourcePlace $place, int $base, int $most): int
    {
        return min($most, $base * (1 + $this->countCappedInARow($place)));
    }

    /** @return array<string, array{last_ok: ?string, latest: ?string, blocked_at: ?string, stalled: int}> */
    public function statusBySource(\DateTimeImmutable $now): array
    {
        $sql = <<<'SQL'
            WITH runs AS (
                SELECT p.source, r.mode, r.outcome, r.started_at, r.finished_at,
                       ROW_NUMBER() OVER (
                           PARTITION BY p.source, r.mode ORDER BY r.finished_at DESC, r.id DESC
                       ) AS position,
                       ROW_NUMBER() OVER (PARTITION BY r.place_id, r.mode ORDER BY r.id DESC) AS place_position
                FROM fetch_run r JOIN source_place p ON p.id = r.place_id
            )
            SELECT source,
                   MAX(finished_at) FILTER (WHERE mode = 'newest' AND outcome IN ('caught_up', 'exhausted', 'capped', 'gave_up', 'baseline')) AS last_ok,
                   MAX(outcome) FILTER (WHERE mode = 'newest' AND position = 1) AS latest,
                   MAX(finished_at) FILTER (WHERE outcome = 'blocked' AND finished_at >= :hourAgo) AS blocked_at,
                   COUNT(*) FILTER (WHERE place_position = 1 AND outcome IS NULL AND started_at < :twoHoursAgo) AS stalled
            FROM runs GROUP BY source
            SQL;

        /** @var array<string, array{last_ok: ?string, latest: ?string, blocked_at: ?string, stalled: int}> $rows */
        $rows = $this->getEntityManager()->getConnection()->executeQuery($sql, [
            'hourAgo' => $now->sub(new \DateInterval('PT1H')),
            'twoHoursAgo' => $now->sub(new \DateInterval('PT2H')),
        ], [
            'hourAgo' => Types::DATETIME_UTC_IMMUTABLE,
            'twoHoursAgo' => Types::DATETIME_UTC_IMMUTABLE,
        ])->fetchAllAssociativeIndexed();

        return $rows;
    }

    /**
     * The end of the pause of a site after its latest blocked run: an hour after the run, or later when an answer of
     * that run asked for more with Retry-After, a number of seconds or an HTTP date (RFC 9110, section 10.2.3).
     */
    public function pausedUntil(Source $source): ?\DateTimeImmutable
    {
        /** @var ?FetchRun $run */
        $run = $this->createQueryBuilder('r')
            ->join('r.place', 'p')
            ->where('p.source = :source')
            ->andWhere('r.outcome = :blocked')
            ->orderBy('r.finishedAt', \SortDirection::Descending)
            ->setParameter('source', $source)
            ->setParameter('blocked', RunOutcome::Blocked)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        if (null === $run?->finishedAt) {
            return null;
        }
        $until = $run->finishedAt->modify('+1 hour');
        foreach ($this->getEntityManager()->getRepository(FetchResponse::class)->findBy(['run' => $run]) as $response) {
            $after = $response->headers['retry-after'][0] ?? null;
            $asked = match (true) {
                !\is_string($after) => null,
                ctype_digit($after) => $response->fetchedAt->modify(\sprintf('+%d seconds', $after)),
                default => \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $after, new \DateTimeZone('UTC')) ?: null,
            };
            if (null !== $asked && $asked > $until) {
                $until = $asked;
            }
        }

        return $until;
    }
}
