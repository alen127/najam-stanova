<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\FetchResponse;
use App\Entity\FetchRun;
use App\Entity\Listing;
use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Source\FetchMode;
use App\Source\ListingData;
use App\Source\PlaceRef;
use App\Source\Source;
use App\Tests\Doctrine\TestSchema;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ListingControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        TestSchema::recreate($em);

        $zagrebCounty = new Location(LocationKind::County, 'Grad Zagreb', 'osm:r226224');
        $zagreb = new Location(LocationKind::City, 'Zagreb', 'osm:n1551865419', $zagrebCounty);
        $tresnjevka = new Location(LocationKind::District, 'Trešnjevka - sjever', 'osm:r2630379', $zagreb);
        $osijekCounty = new Location(LocationKind::County, 'Osječko-baranjska županija', 'osm:r2');
        $osijek = new Location(LocationKind::City, 'Osijek', 'osm:n1', $osijekCounty);
        $zagrebPlace = new SourcePlace(Source::Oglasnik, '7442', 'Grad Zagreb', null, $zagreb, watched: true);
        $centar = SourcePlace::discovered($zagrebPlace, new PlaceRef('7510', 'Centar'));
        $tresnjevkaPlace = new SourcePlace(Source::Oglasnik, '7681', 'Trešnjevka', $zagrebPlace, $tresnjevka);
        $osijekPlace = new SourcePlace(Source::Oglasnik, '7000', 'Osijek', null, $osijek, watched: true);
        $earlier = $this->response($zagrebPlace, '2026-12-13 08:00 UTC');
        $later = $this->response($zagrebPlace, '2026-12-13 20:00 UTC');
        array_map($em->persist(...), [$zagrebCounty, $zagreb, $osijekCounty, $tresnjevka, $osijek, $zagrebPlace, $centar, $tresnjevkaPlace, $osijekPlace, $earlier->run, $earlier, $later->run, $later]);
        $em->persist(new Listing($centar, $this->data('1', 'Stan u centru', 900, 45.0, 3.0, 2.0), $earlier));
        $em->persist(new Listing($tresnjevkaPlace, $this->data('2', 'Garsonijera na Trešnjevci', 450, 25.0, 0.0, 1.0, bumpedAt: '2026-12-13 19:00 UTC'), $later));
        $em->persist(new Listing($zagrebPlace, $this->data('3', 'Stan bez cijene', null, 60.0, 2.0, 101.0), $later));
        $em->persist(new Listing($osijekPlace, $this->data('4', 'Stan u Osijeku', 300, 40.0, 1.0, 1.0), $later));
        $em->flush();
    }

    /** Newest first: the listings we saw last, and among those the one the site renewed last. */
    public function testShowsTheListingsOfZagrebNewestFirst(): void
    {
        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Najam stanova u Zagrebu');
        self::assertSame(['Garsonijera na Trešnjevci', 'Stan bez cijene', 'Stan u centru'], $this->titles());
        self::assertSame(
            ['Garsonijera na Trešnjevci', '450 €', '25 m²', '18,0', 'garsonijera', '1. kat', 'Trešnjevka', 'privatni', 'Oglasnik', '13. 12. 2026. 21:00'],
            $crawler->filter('tbody tr')->first()->filter('td')->slice(1)->each(static fn ($td): string => trim($td->text())),
        );
        self::assertSame('https://oglasnik.hr/stanovi-najam/oglas-2', $crawler->filter('tbody tr a')->first()->attr('href'));
        self::assertSame('https://media.oglasnik.hr/2.jpg', $crawler->filter('tbody tr img')->first()->attr('src'));
        self::assertSame('penthouse', $crawler->filter('tbody tr')->eq(1)->filter('td')->eq(6)->text());
    }

    public function testSortsByPriceBothWaysWithTheMissingPriceLast(): void
    {
        $this->client->request('GET', '/?sort=price');
        self::assertSame(['Garsonijera na Trešnjevci', 'Stan u centru', 'Stan bez cijene'], $this->titles());

        $this->client->clickLink('Cijena');
        self::assertSame(['Stan u centru', 'Garsonijera na Trešnjevci', 'Stan bez cijene'], $this->titles());
    }

    public function testAnUnknownSortIsNotFound(): void
    {
        $this->client->request('GET', '/?sort=title');

        self::assertResponseStatusCodeSame(404);
    }

    /** @return list<string> */
    private function titles(): array
    {
        return $this->client->getCrawler()->filter('tbody td:nth-child(2)')->each(static fn ($td): string => $td->text());
    }

    private function response(SourcePlace $place, string $at): FetchResponse
    {
        $time = new \DateTimeImmutable($at);

        return new FetchResponse(new FetchRun($place, FetchMode::Newest, 1, $time), 'https://oglasnik.hr/stanovi-najam', 200, [], str_repeat('0', 64), $time);
    }

    private function data(string $id, string $title, ?int $price, float $area, float $rooms, float $floor, string $bumpedAt = '2026-12-13 07:00 UTC'): ListingData
    {
        return new ListingData(
            externalId: $id,
            url: "https://oglasnik.hr/stanovi-najam/oglas-$id",
            title: $title,
            places: [],
            priceEur: $price,
            previousPriceEur: null,
            areaM2: $area,
            rooms: $rooms,
            floor: $floor,
            floorTo: $floor,
            lat: null,
            lon: null,
            precision: null,
            privateSeller: '2' === $id,
            photoUrl: "https://media.oglasnik.hr/$id.jpg",
            publishedAt: null,
            bumpedAt: new \DateTimeImmutable($bumpedAt),
            promoted: false,
        );
    }
}
