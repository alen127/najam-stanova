<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DetailClaim;
use App\Entity\FetchRun;
use App\Source\Source;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<DetailClaim> */
final class DetailClaimRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DetailClaim::class);
    }

    /**
     * Takes the claim in its own statement, committed before it returns. A unique violation in a flush would
     * close the entity manager, and ON CONFLICT DO NOTHING reports the conflict as 0 rows instead.
     *
     * @return bool false when the listing was already claimed, by this run or any other
     */
    // @phpstan-ignore shipmonk.deadMethod (DetailFetcher calls it, unit U4 of docs/plans/detail-plan.md)
    public function claim(FetchRun $run, Source $source, string $externalId): bool
    {
        return 1 === $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO detail_claim (run_id, source, external_id) VALUES (?, ?, ?) ON CONFLICT DO NOTHING',
            [$run->id, $source->value, $externalId],
        );
    }
}
