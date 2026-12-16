<?php

declare(strict_types=1);

namespace App\Import;

use App\Entity\FetchResponse;
use App\Entity\Listing;
use App\Entity\ListingDetail;
use App\Entity\SourcePlace;
use App\Repository\ListingDetailRepository;
use App\Repository\ListingRepository;
use App\Repository\SourcePlaceRepository;
use App\Scraper\DetailData;
use App\Scraper\ListingData;
use App\Scraper\ParsedPage;
use App\Scraper\Source;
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
     * The caller flushes, so that the listings, the details and the parsed response are written in one
     * transaction.
     *
     * @return list<string> one line for each detail whose listing is not in the database
     */
    public function save(FetchResponse $response, ParsedPage $page): array
    {
        $searched = $response->run->place;
        $listingsById = $this->listings->findByExternalIds($searched->source, array_map(static fn (ListingData|DetailData $data): string => $data->externalId, [...$page->listings, ...$page->details]));
        $detailsById = [] === $page->details ? [] : $this->details->findByListings(array_values($listingsById));
        [$byId, $byName] = $this->placesByIdAndByName($searched->source);

        foreach ($page->listings as $data) {
            $place = $searched;
            foreach ($data->places as $ref) {
                $parent = $place;
                $place = null === $ref->externalId
                    ? $byName[$parent][$ref->name] ??= SourcePlace::discovered($parent, $ref)
                    : $byId[$ref->externalId] ??= SourcePlace::discovered($parent, $ref);
                $this->em->persist($place);
            }
            if (isset($listingsById[$data->externalId])) {
                $listingsById[$data->externalId]->observe($place, $data, $response);
            } else {
                $listingsById[$data->externalId] = $listing = new Listing($place, $data, $response);
                $this->em->persist($listing);
            }
        }

        $unknown = [];
        foreach ($page->details as $data) {
            if (isset($detailsById[$data->externalId])) {
                $detailsById[$data->externalId]->observe($data, $response);
            } elseif (isset($listingsById[$data->externalId])) {
                $detailsById[$data->externalId] = $detail = new ListingDetail($listingsById[$data->externalId], $data, $response);
                $this->em->persist($detail);
            } else {
                $unknown[] = \sprintf('detail %s: no listing has this id', $data->externalId);
            }
        }

        return $unknown;
    }

    /** @return array{array<string, SourcePlace>, \WeakMap<SourcePlace, array<string, SourcePlace>>} the places by id, and by parent and name */
    private function placesByIdAndByName(Source $source): array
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
