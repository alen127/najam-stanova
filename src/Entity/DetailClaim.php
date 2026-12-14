<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\DetailClaimRepository;
use App\Source\Source;
use Doctrine\ORM\Mapping as ORM;

/**
 * A listing whose detail is asked for at most once. Written by DetailClaimRepository::claim() before the
 * request, never deleted. A claim without a response whose detailOf is its listing is an unanswered claim.
 */
#[ORM\Entity(repositoryClass: DetailClaimRepository::class)]
#[ORM\UniqueConstraint(columns: ['source', 'external_id'])]
class DetailClaim
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'detail_claim_run')]
    public private(set) FetchRun $run;

    #[ORM\Column(length: 16, enumType: Source::class)]
    public private(set) Source $source;

    #[ORM\Column]
    public private(set) string $externalId;
}
