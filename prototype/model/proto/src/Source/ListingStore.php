<?php

declare(strict_types=1);

namespace App\Source;

use App\Entity\FetchResponse;
use App\Entity\Listing;
use App\Entity\SourcePlace;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ListingStore
{
    /**
     * Brings the listings up to date with one parsed response, for the place the response was fetched for.
     * It works in the caller's transaction, which also records that the response was parsed.
     *
     * @param list<ListingData> $items
     *
     * @return list<Listing> the listings that did not exist before this call
     */
    public function save(EntityManagerInterface $em, FetchResponse $response, array $items): array
    {
        $searched = $response->run->place;
        /** @var array<string, Listing> $known */
        $known = $em->createQuery('SELECT l FROM '.Listing::class.' l INDEX BY l.externalId WHERE l.source = :source AND l.externalId IN (:ids)')
            ->setParameter('source', $searched->source)
            ->setParameter('ids', array_map(static fn (ListingData $item): string => $item->externalId, $items))
            ->getResult();
        $places = $this->placesOf($em, $searched->source);

        $new = [];
        foreach ($items as $item) {
            $place = $searched;
            foreach ($item->places as $ref) {
                $key = self::key($place, $ref);
                $place = $places[$key] ??= SourcePlace::discovered($place, $ref);
                $em->persist($place);
            }
            if (isset($known[$item->externalId])) {
                $known[$item->externalId]->observe($place, $item, $response);
            } else {
                // Kept in $known: offset paging repeats an item when a new listing arrives between two pages.
                $new[] = $known[$item->externalId] = new Listing($place, $item, $response);
                $em->persist($known[$item->externalId]);
            }
        }

        return $new;
    }

    /**
     * Every place of the site that we know, under the keys that a PlaceRef can have. A site has a few thousand at most.
     *
     * @return array<string, SourcePlace>
     */
    private function placesOf(EntityManagerInterface $em, Source $source): array
    {
        $places = [];
        foreach ($em->getRepository(SourcePlace::class)->findBy(['source' => $source]) as $place) {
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
