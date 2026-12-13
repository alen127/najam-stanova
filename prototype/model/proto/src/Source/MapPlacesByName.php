<?php

declare(strict_types=1);

namespace App\Source;

use App\Entity\Location;
use App\Entity\SourcePlace;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The rule that maps places without a person: an unmapped place whose parent is mapped gets the one location
 * directly below its own that has the same name. Names are compared without case, diacritics and punctuation, and without the words
 * that OpenStreetMap puts in front of a name. A near spelling ("Kostabella", "Gornji grad / Centar") is left to a person.
 */
final readonly class MapPlacesByName
{
    private const array PREFIXES = ['gradska cetvrt ', 'gradski kotar ', 'mjesni odbor '];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return int how many places it mapped */
    public function __invoke(): int
    {
        $mapped = 0;
        $below = [];
        // By id: a place is older than the places below it, so a district is mapped before its neighbourhoods are tried.
        foreach ($this->em->getRepository(SourcePlace::class)->findBy(['mapped' => false], ['id' => 'ASC']) as $place) {
            if (false === $place->parent?->mapped) {
                // Its location is only inherited, from higher up than its parent. A name found there says nothing about it.
                continue;
            }
            $in = $place->location;
            $below[spl_object_id($in)] ??= $this->em->getRepository(Location::class)->findBy(['parent' => $in]);
            $same = array_filter($below[spl_object_id($in)], static fn (Location $location): bool => self::key($location->name) === self::key($place->name));
            if (1 === \count($same)) {
                $place->mapTo(current($same));
                ++$mapped;
            }
        }

        return $mapped;
    }

    /** "Gradska četvrt Trešnjevka – jug" and "Trešnjevka - Jug" both give "tresnjevka jug". */
    public static function key(string $name): string
    {
        $name = strtr(mb_strtolower($name), ['č' => 'c', 'ć' => 'c', 'đ' => 'd', 'š' => 's', 'ž' => 'z']);
        $name = trim((string) preg_replace('/[^a-z0-9]+/', ' ', $name));
        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return substr($name, \strlen($prefix));
            }
        }

        return $name;
    }
}
