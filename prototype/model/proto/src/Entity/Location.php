<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A place in our own tree: county > city > district > neighbourhood. Seeded from official data, never from a site.
 * Zagreb is a city here, whatever the sites make of it.
 */
#[ORM\Entity]
class Location
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    public function __construct(
        #[ORM\Column(length: 16, enumType: LocationKind::class)]
        public private(set) LocationKind $kind,
        #[ORM\Column]
        public private(set) string $name,
        #[ORM\ManyToOne, ORM\JoinColumn(foreignKeyName: 'location_parent')]
        public private(set) ?self $parent = null,
        /** The id in the register the row came from, so that an import can run again and update it. */
        #[ORM\Column(unique: true, nullable: true)]
        public private(set) ?string $ref = null,
    ) {
        if (null === $parent ? LocationKind::County !== $kind : !$parent->kind->isBroaderThan($kind)) {
            throw new \InvalidArgumentException('A county has no parent, and every other location has a broader one.');
        }
    }
}
