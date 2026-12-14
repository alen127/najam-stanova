<?php

declare(strict_types=1);

namespace App\Fetch;

use App\Entity\FetchResponse;
use App\Entity\Listing;
use App\Entity\SourcePlace;
use App\Repository\ListingRepository;
use App\Repository\SourcePlaceRepository;
use App\Source\ListingData;
use App\Source\Source;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ListingStore
{
    public function __construct(
        private EntityManagerInterface $em,
        private ListingRepository $listings,
        private SourcePlaceRepository $places,
    ) {
    }

    /**
     * The caller flushes, so that the listings and the parsed response are written in one transaction.
     *
     * @param list<ListingData> $items
     *
     * @return list<Listing> the listings that did not exist before this call
     */
    public function save(FetchResponse $response, array $items): array
    {
        $searched = $response->run->place;
        $known = $this->listings->findByExternalIds($searched->source, array_map(static fn (ListingData $item): string => $item->externalId, $items));
        [$byId, $byName] = $this->placesOf($searched->source);

        $new = [];
        foreach ($items as $item) {
            $place = $searched;
            foreach ($item->places as $ref) {
                $parent = $place;
                $place = null === $ref->externalId
                    ? $byName[$parent][$ref->name] ??= SourcePlace::discovered($parent, $ref)
                    : $byId[$ref->externalId] ??= SourcePlace::discovered($parent, $ref);
                $this->em->persist($place);
            }
            if (isset($known[$item->externalId])) {
                $known[$item->externalId]->observe($place, $item, $response);
            } else {
                $new[] = $listing = new Listing($place, $item, $response);
                $this->em->persist($listing);
            }
        }

        return $new;
    }

    /** @return array{array<string, SourcePlace>, \WeakMap<SourcePlace, array<string, SourcePlace>>} the places by id, and by parent and name */
    private function placesOf(Source $source): array
    {
        $byId = [];
        /** @var \WeakMap<SourcePlace, array<string, SourcePlace>> $byName */
        $byName = new \WeakMap();
        foreach ($this->places->findBy(['source' => $source]) as $place) {
            if (null !== $place->parent) {
                $byName[$place->parent][$place->name] = $place;
            }
            if (null !== $place->externalId) {
                $byId[$place->externalId] = $place;
            }
        }

        return [$byId, $byName];
    }
}
