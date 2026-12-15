<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\LocationRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * A place in our own tree: county > city > district > neighbourhood. Imported from OpenStreetMap, never from a site.
 * Zagreb is a city here, whatever the sites make of it.
 */
#[ORM\Entity(repositoryClass: LocationRepository::class)]
class Location
{
    private const string REF_PATTERN = '/^(osm:[rwn]\d+|manual:[a-z0-9]+(-[a-z0-9]+)*)$/';

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    public function __construct(
        #[ORM\Column(length: 16, enumType: LocationKind::class)]
        public private(set) LocationKind $kind,
        #[ORM\Column]
        public private(set) string $name,
        #[ORM\Column(unique: true)]
        public private(set) string $ref,
        #[ORM\ManyToOne, ORM\JoinColumn(foreignKeyName: 'location_parent')]
        public private(set) ?self $parent = null,
    ) {
        if (1 !== preg_match(self::REF_PATTERN, $ref)) {
            throw new \InvalidArgumentException(\sprintf('"%s" does not say where the location comes from.', $ref));
        }
        if (null === $parent ? LocationKind::County !== $kind : !$parent->kind->isBroaderThan($kind)) {
            throw new \InvalidArgumentException('A county has no parent, and every other location has a broader one.');
        }
    }

    /** The name in the URL of the city's listings: "varazdin" for Varaždin. */
    public function slug(): string
    {
        return new AsciiSlugger()->slug($this->name)->lower()->toString();
    }

    /** The city that this location is or lies in. Null for a county. */
    public function city(): ?self
    {
        return LocationKind::City === $this->kind ? $this : $this->parent?->city();
    }
}
