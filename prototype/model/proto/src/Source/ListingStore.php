<?php

declare(strict_types=1);

namespace App\Source;

use App\Entity\Listing;
use App\Entity\SourcePlace;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ListingStore
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * Brings the listings up to date with one parsed response. $searched is the place the response was fetched
     * for, $at is when. Does not flush: the caller's transaction also records that the response was parsed.
     *
     * @param list<ListingData> $items
     *
     * @return list<Listing> the listings that did not exist before this call
     */
    public function save(SourcePlace $searched, array $items, \DateTimeImmutable $at): array
    {
        /** @var array<string, Listing> $known */
        $known = $this->em->createQuery('SELECT l FROM '.Listing::class.' l INDEX BY l.externalId WHERE l.source = :source AND l.externalId IN (:ids)')
            ->setParameter('source', $searched->source)
            ->setParameter('ids', array_map(static fn (ListingData $item): string => $item->externalId, $items))
            ->getResult();
        $places = $this->placesOf($searched->source);

        $new = [];
        foreach ($items as $item) {
            $place = $searched;
            foreach ($item->places as $ref) {
                $key = self::key($place, $ref);
                $place = $places[$key] ??= SourcePlace::discovered($place, $ref);
                $this->em->persist($place);
            }
            if (isset($known[$item->externalId])) {
                $known[$item->externalId]->observe($place, $item, $at);
            } else {
                // Kept in $known: offset paging repeats an item when a new listing arrives between two pages.
                $new[] = $known[$item->externalId] = new Listing($place, $item, $at);
                $this->em->persist($known[$item->externalId]);
            }
        }

        return $new;
    }

    /**
     * Every place of the site that we know, under the keys that a PlaceRef can have. A site has a few thousand at most.
     *
     * @return array<string, SourcePlace>
     */
    private function placesOf(Source $source): array
    {
        $places = [];
        foreach ($this->em->getRepository(SourcePlace::class)->findBy(['source' => $source]) as $place) {
            if (null !== $place->parent) {
                $places[self::key($place->parent, new PlaceRef(null, $place->name))] = $place;
            }
            if (null !== $place->externalId) {
                $places[self::key($place, new PlaceRef($place->externalId, $place->name))] = $place;
            }
        }

        return $places;
    }

    /** A site's id finds a place wherever it sits. A name finds it only under its parent. */
    private static function key(SourcePlace $parent, PlaceRef $ref): string
    {
        return null !== $ref->externalId ? 'id '.$ref->externalId : 'in '.spl_object_id($parent).' '.$ref->name;
    }
}
