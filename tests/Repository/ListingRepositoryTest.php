<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Listing;
use App\Entity\ListingDetail;
use App\Entity\LocationPrecision;
use App\Listing\ListingView;
use App\Repository\ListingRepository;
use App\Scraper\DetailData;
use App\Scraper\Source;
use App\Tests\Factory\FetchResponseFactory;
use App\Tests\Factory\ListingDataFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Factory\SourcePlaceFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use function Zenstruck\Foundry\Persistence\save;

final class ListingRepositoryTest extends KernelTestCase
{
    public function testTheDetailWinsForRoomsFloorAndPointEachTakenWholeFromOneSide(): void
    {
        $listing = $this->listing([
            'rooms' => 1.0,
            'floor' => 2.0,
            'floorTo' => 2.0,
            'lat' => 45.8,
            'lon' => 15.9,
            'precision' => LocationPrecision::Approximate,
        ]);
        $this->detail($listing, new DetailData($listing->externalId, rooms: 2.0, floor: 6.0, floorTo: 10.0, lat: 45.81, lon: 15.97, precision: LocationPrecision::Exact));

        $view = $this->view($listing);

        self::assertSame(
            [2.0, 6.0, 10.0, 45.81, 15.97, LocationPrecision::Exact],
            [$view->rooms, $view->floor, $view->floorTo, $view->lat, $view->lon, $view->locationPrecision],
        );
    }

    public function testTheListKeepsWhatTheDetailDoesNotHave(): void
    {
        $listing = $this->listing([
            'rooms' => 1.5,
            'floor' => 3.0,
            'floorTo' => 3.0,
            'lat' => 45.8,
            'lon' => 15.9,
            'precision' => LocationPrecision::Approximate,
        ]);
        $this->detail($listing, new DetailData($listing->externalId, description: 'Stan.'));

        $view = $this->view($listing);

        self::assertSame(
            [1.5, 3.0, 3.0, 45.8, 15.9, LocationPrecision::Approximate],
            [$view->rooms, $view->floor, $view->floorTo, $view->lat, $view->lon, $view->locationPrecision],
        );
        self::assertSame('Stan.', $view->detail?->description);
    }

    public function testAListingWithoutADetailHasTheListsValues(): void
    {
        $listing = $this->listing(['rooms' => 2.0, 'publishedAt' => new \DateTimeImmutable('2026-12-01 10:00 UTC')]);

        $view = $this->view($listing);

        self::assertNull($view->detail);
        self::assertSame(2.0, $view->rooms);
        self::assertEquals(new \DateTimeImmutable('2026-12-01 10:00 UTC'), $view->publishedAt);
    }

    public function testThePublicationIsTheEarlierOfTheTwo(): void
    {
        $detailEarlier = $this->listing(['publishedAt' => new \DateTimeImmutable('2026-12-01 10:00 UTC')]);
        $this->detail($detailEarlier, new DetailData($detailEarlier->externalId, publishedAt: new \DateTimeImmutable('2026-11-20 08:30 UTC')));
        $listEarlier = $this->listing(['publishedAt' => new \DateTimeImmutable('2026-11-01 10:00 UTC')]);
        $this->detail($listEarlier, new DetailData($listEarlier->externalId, publishedAt: new \DateTimeImmutable('2026-11-20 08:30 UTC')));
        $onlyDetail = $this->listing([]);
        $this->detail($onlyDetail, new DetailData($onlyDetail->externalId, publishedAt: new \DateTimeImmutable('2026-11-20 08:30 UTC')));

        $publishedAt = $this->view($detailEarlier)->publishedAt;
        self::assertInstanceOf(\DateTimeImmutable::class, $publishedAt);
        self::assertSame('2026-11-20T08:30:00+00:00', $publishedAt->format(\DATE_ATOM));
        self::assertEquals(new \DateTimeImmutable('2026-11-01 10:00 UTC'), $this->view($listEarlier)->publishedAt);
        self::assertEquals(new \DateTimeImmutable('2026-11-20 08:30 UTC'), $this->view($onlyDetail)->publishedAt);
    }

    public function testThePricesComeOldestFirstWithTheSitesOwnEarlierPriceFirst(): void
    {
        $place = SourcePlaceFactory::createOne();
        $listing = ListingFactory::createOne([
            'place' => $place,
            'response' => FetchResponseFactory::new(['fetchedAt' => new \DateTimeImmutable('2026-12-13 20:00 UTC')]),
            'data' => ListingDataFactory::new(['externalId' => '4711', 'priceEur' => 850, 'previousPriceEur' => 1000]),
        ]);
        $earlier = FetchResponseFactory::createOne(['fetchedAt' => new \DateTimeImmutable('2026-12-13 08:00 UTC')]);
        $listing->observe($place, ListingDataFactory::createOne(['externalId' => '4711', 'priceEur' => 900]), $earlier);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $prices = $this->view($listing)->prices;

        self::assertSame([1000, 900, 850], array_map(static fn ($price): int => $price->priceEur, $prices));
        self::assertSame([null, '2026-12-13 08:00', '2026-12-13 20:00'], array_map(static fn ($price): ?string => $price->seenAt?->format('Y-m-d H:i'), $prices));
    }

    public function testAnUnknownListingHasNoView(): void
    {
        $listing = $this->listing([]);
        $repository = self::getContainer()->get(ListingRepository::class);

        self::assertNull($repository->findView(Source::Njuskalo, $listing->externalId));
        self::assertNull($repository->findView($listing->source, 'unknown'));
    }

    /** @param array<string, mixed> $data */
    private function listing(array $data): Listing
    {
        return ListingFactory::createOne(['data' => ListingDataFactory::new($data)]);
    }

    private function detail(Listing $listing, DetailData $data): void
    {
        save(new ListingDetail($listing, $data, FetchResponseFactory::createOne()));
    }

    private function view(Listing $listing): ListingView
    {
        $view = self::getContainer()->get(ListingRepository::class)->findView($listing->source, $listing->externalId);
        self::assertNotNull($view);

        return $view;
    }
}
