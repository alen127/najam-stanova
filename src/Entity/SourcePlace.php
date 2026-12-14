<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SourcePlaceRepository;
use App\Source\PlaceRef;
use App\Source\Source;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * A place as one site knows it, in that site's own tree, and the location of ours that it stands for.
 * A place that nobody has mapped yet has the location of its parent: the unmapped list is `mapped = false`.
 */
#[ORM\Entity(repositoryClass: SourcePlaceRepository::class)]
#[ORM\UniqueConstraint(columns: ['source', 'external_id'])]
class SourcePlace
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    /** The narrowest location of ours that contains this place. */
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'source_place_location')]
    public private(set) Location $location;

    /** A person or a rule has decided where this place belongs. False: the location is inherited from the parent. */
    #[ORM\Column]
    public private(set) bool $mapped;

    /** @var Collection<int, self> */
    #[ORM\OneToMany(targetEntity: self::class, mappedBy: 'parent')]
    private Collection $children;

    public function __construct(
        #[ORM\Column(length: 16, enumType: Source::class)]
        public private(set) Source $source,
        /** The site's id. Null when the site's list gives a name only (Njuškalo). */
        #[ORM\Column(nullable: true)]
        public private(set) ?string $externalId,
        #[ORM\Column]
        public private(set) string $name,
        #[ORM\ManyToOne(inversedBy: 'children'), ORM\JoinColumn(foreignKeyName: 'source_place_parent')]
        public private(set) ?self $parent,
        Location $location,
        /** The fetch asks the site for the listings of this place. Set for the cities that this instance follows. */
        #[ORM\Column]
        public private(set) bool $watched = false,
    ) {
        $this->location = $location;
        $this->mapped = true;
        $this->children = new ArrayCollection();
    }

    public static function discovered(self $parent, PlaceRef $ref): self
    {
        $place = new self($parent->source, $ref->externalId, $ref->name, $parent, $parent->location);
        $place->mapped = false;
        $parent->children->add($place);

        return $place;
    }

    /** Every listing of this place, and of the unmapped places below it, is in $location from now on. */
    public function mapTo(Location $location): void
    {
        $this->mapped = true;
        $this->moveTo($location);
    }

    public function watch(bool $watched): void
    {
        $this->watched = $watched;
    }

    /** How deep the place sits in the site's tree. 0 is the site's county level. */
    public function depth(): int
    {
        return null === $this->parent ? 0 : 1 + $this->parent->depth();
    }

    private function moveTo(Location $location): void
    {
        $this->location = $location;
        foreach ($this->children as $child) {
            $child->mapped || $child->moveTo($location);
        }
    }
}
