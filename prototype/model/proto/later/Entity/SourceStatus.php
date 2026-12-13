<?php

declare(strict_types=1);

namespace App\Later\Entity;

use App\Source\Source;
use Doctrine\ORM\Mapping as ORM;

/** The one thing about a site that a person sets. Last fetch and backoff are read from fetch_run. */
#[ORM\Entity]
class SourceStatus
{
    public function __construct(
        #[ORM\Id, ORM\Column(length: 16, enumType: Source::class)]
        public private(set) Source $source,
        #[ORM\Column]
        public bool $enabled = true,
    ) {
    }
}
