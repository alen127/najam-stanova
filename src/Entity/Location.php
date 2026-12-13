<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A place in our own tree: county > city > district > neighbourhood. Imported from OpenStreetMap, never from a site.
 * Zagreb is a city here, whatever the sites make of it.
 */
#[ORM\Entity]
class Location
{
    /**
     * Where a row comes from: an OpenStreetMap relation, way or node, or a slug that a person chose.
     * Another source would get a prefix of its own here.
     */
    private const string REF = '/^(osm:[rwn]\d+|manual:[a-z0-9]+(-[a-z0-9]+)*)$/';

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    public function __construct(
        #[ORM\Column(length: 16, enumType: LocationKind::class)]
        public private(set) LocationKind $kind,
        #[ORM\Column]
        public private(set) string $name,
        /** The key of the import: "osm:r3173895", "osm:w1070593462", "osm:n4749133276", "manual:zagreb-okolica". */
        #[ORM\Column(unique: true)]
        public private(set) string $ref,
        #[ORM\ManyToOne, ORM\JoinColumn(foreignKeyName: 'location_parent')]
        public private(set) ?self $parent = null,
    ) {
        if (1 !== preg_match(self::REF, $ref)) {
            throw new \InvalidArgumentException(\sprintf('"%s" does not say where the location comes from.', $ref));
        }
        if (null === $parent ? LocationKind::County !== $kind : !$parent->kind->isBroaderThan($kind)) {
            throw new \InvalidArgumentException('A county has no parent, and every other location has a broader one.');
        }
    }
}
