<?php

declare(strict_types=1);

namespace App\Fetch;

use App\Entity\FetchResponse;
use App\Entity\Listing;
use App\Entity\ListingDetail;
use App\Entity\SourcePlace;
use App\Repository\ListingDetailRepository;
use App\Repository\ListingRepository;
use App\Repository\SourcePlaceRepository;
use App\Source\DetailData;
use App\Source\ListingData;
use App\Source\ParsedPage;
use App\Source\Source;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ListingStore
{
    public function __construct(
        private EntityManagerInterface $em,
        private ListingRepository $listings,
        private ListingDetailRepository $details,
        private SourcePlaceRepository $places,
    ) {
    }

    /**
     * Saves the items, then the details. The caller flushes, so that the listings, the details and the parsed
     * response are written in one transaction.
     *
     * @return list<string> one line for each detail whose listing is not in the database
     */
    public function save(FetchResponse $response, ParsedPage $page): array
    {
        $searched = $response->run->place;
        $known = $this->listings->findByExternalIds($searched->source, array_map(static fn (ListingData|DetailData $data): string => $data->externalId, [...$page->items, ...$page->details]));
        $details = [] === $page->details ? [] : $this->details->findByListings(array_values($known));
        [$byId, $byName] = $this->placesOf($searched->source);

        foreach ($page->items as $item) {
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
                $known[$item->externalId] = $listing = new Listing($place, $item, $response);
                $this->em->persist($listing);
            }
        }

        $unknown = [];
        foreach ($page->details as $data) {
            if (isset($details[$data->externalId])) {
                $details[$data->externalId]->observe($data, $response);
            } elseif (isset($known[$data->externalId])) {
                $details[$data->externalId] = $detail = new ListingDetail($known[$data->externalId], $data, $response);
                $this->em->persist($detail);
            } else {
                $unknown[] = \sprintf('detail %s: no listing has this id', $data->externalId);
            }
        }

        return $unknown;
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
