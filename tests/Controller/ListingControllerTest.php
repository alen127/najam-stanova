<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\FetchResponse;
use App\Entity\Listing;
use App\Entity\ListingDetail;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Scraper\DetailData;
use App\Scraper\PlaceRef;
use App\Tests\Factory\FetchResponseFactory;
use App\Tests\Factory\ListingDataFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Factory\LocationFactory;
use App\Tests\Factory\SourcePlaceFactory;
use App\Tests\Story\ZagrebStory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

use function Zenstruck\Foundry\Persistence\save;

final class ListingControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private Listing $tresnjevka;
    private SourcePlace $split;
    private Listing $bacvice;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $zagreb = ZagrebStory::oglasnik();
        $centar = save(SourcePlace::discovered($zagreb, new PlaceRef('7510', 'Centar')));
        $tresnjevka = SourcePlaceFactory::createOne(['name' => 'Trešnjevka', 'parent' => $zagreb, 'location' => LocationFactory::new(['kind' => LocationKind::District, 'parent' => ZagrebStory::city()])]);
        $osijek = SourcePlaceFactory::createOne(['location' => LocationFactory::new(['kind' => LocationKind::City, 'name' => 'Osijek', 'parent' => LocationFactory::new()])]);
        $earlier = FetchResponseFactory::createOne(['fetchedAt' => new \DateTimeImmutable('2026-12-13 08:00 UTC')]);
        $later = FetchResponseFactory::createOne(['fetchedAt' => new \DateTimeImmutable('2026-12-13 20:00 UTC')]);
        $this->listing($centar, $earlier, ['title' => 'Stan u centru', 'priceEur' => 900, 'rooms' => 2.0]);
        $this->tresnjevka = $this->listing($tresnjevka, $later, [
            'title' => 'Garsonijera na Trešnjevci',
            'url' => 'https://oglasnik.hr/stanovi-najam/oglas-2',
            'priceEur' => 450,
            'areaM2' => 25.0,
            'rooms' => 0.0,
            'floor' => 1.0,
            'floorTo' => 1.0,
            'privateSeller' => true,
            'photoUrl' => 'https://media.oglasnik.hr/2.jpg',
            'bumpedAt' => new \DateTimeImmutable('2026-12-13 19:00 UTC'),
        ]);
        $this->listing($zagreb, $later, ['title' => 'Stan bez cijene', 'priceEur' => null, 'rooms' => null, 'floor' => 101.0, 'floorTo' => 101.0, 'bumpedAt' => new \DateTimeImmutable('2026-12-13 07:00 UTC')]);
        $this->listing($osijek, $later, ['title' => 'Stan u Osijeku']);
        $splitCity = LocationFactory::createOne(['kind' => LocationKind::City, 'name' => 'Split', 'parent' => LocationFactory::new()]);
        $this->split = SourcePlaceFactory::createOne(['name' => 'Split', 'location' => $splitCity, 'watched' => true]);
        $bacvice = SourcePlaceFactory::createOne(['name' => 'Bačvice', 'parent' => $this->split, 'location' => LocationFactory::new(['kind' => LocationKind::District, 'parent' => $splitCity])]);
        $this->bacvice = $this->listing($bacvice, $later, ['title' => 'Stan na Bačvicama', 'priceEur' => 800]);
    }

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
        self::assertSame('/oglas/oglasnik/'.$this->tresnjevka->externalId, $crawler->filter('tbody tr a')->first()->attr('href'));
        self::assertSame('https://media.oglasnik.hr/2.jpg', $crawler->filter('tbody tr img')->first()->attr('src'));
        self::assertSame('penthouse', $crawler->filter('tbody tr')->eq(1)->filter('td')->eq(6)->text());
    }

    public function testAnotherCityShowsItsOwnListingsAndName(): void
    {
        $this->client->request('GET', '/split');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Najam stanova u Splitu');
        self::assertSelectorTextSame('title', 'Najam stanova u Splitu');
        self::assertSame(['Stan na Bačvicama'], $this->titles());
    }

    public function testOffersTheCitiesThatHaveAWatchedPlace(): void
    {
        $crawler = $this->client->request('GET', '/split');

        self::assertSame(
            [['Split', '/split', 'page'], ['Zagreb', '/', null]],
            $crawler->filter('nav[aria-label="Grad"] a')->each(static fn ($a): array => [$a->text(), $a->attr('href'), $a->attr('aria-current')]),
        );
    }

    public function testAnUnknownCityOrACityWithoutAWatchedPlaceIsNotFound(): void
    {
        $this->client->request('GET', '/pula');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/osijek');
        self::assertResponseStatusCodeSame(404);
    }

    public function testSortAndPageLinksKeepTheCity(): void
    {
        ListingFactory::createMany(100, ['place' => $this->split, 'data' => ListingDataFactory::new(['priceEur' => 500])]);

        $crawler = $this->client->request('GET', '/split?sort=price');
        self::assertSame('/split?sort=price&dir=desc', $crawler->selectLink('Cijena')->attr('href'));
        self::assertSame('/?sort=price', $crawler->filter('nav[aria-label="Grad"]')->selectLink('Zagreb')->attr('href'));
        self::assertSelectorTextContains('.pages', 'Stranica 1 od 2');

        $this->client->click($crawler->filter('a[aria-label="Sljedeća stranica"]')->link());
        self::assertSelectorTextSame('h1', 'Najam stanova u Splitu');
        self::assertSelectorTextContains('.pages', 'Stranica 2 od 2');
        self::assertSame(['Stan na Bačvicama'], $this->titles());
        self::assertSame('/split?sort=price', $this->client->getCrawler()->filter('nav[aria-label="Grad"]')->selectLink('Split')->attr('href'));

        $this->client->click($this->client->getCrawler()->filter('a[aria-label="Prethodna stranica"]')->link());
        self::assertSelectorTextContains('.pages', 'Stranica 1 od 2');
        self::assertSelectorTextSame('h1', 'Najam stanova u Splitu');
    }

    public function testPagesOfAHundredKeepTheOrderAcrossThePageAndCountEveryListingOfTheCity(): void
    {
        $this->client->request('GET', '/split');
        self::assertSelectorTextSame('.masthead > p', '1 oglas');
        self::assertSelectorNotExists('.pages');
        $this->client->request('GET', '/');
        self::assertSelectorTextSame('.masthead > p', '3 oglasa');

        ListingFactory::createMany(99, fn (int $i): array => ['place' => $this->split, 'data' => ListingDataFactory::new(['title' => "Stan $i", 'priceEur' => 300 + $i])]);
        $this->listing($this->split, FetchResponseFactory::createOne(), ['title' => 'Stan bez cijene', 'priceEur' => null]);

        $crawler = $this->client->request('GET', '/split?sort=price');
        self::assertSelectorTextSame('.masthead > p', '101 oglas');
        self::assertSelectorTextSame('.pages span', 'Stranica 1 od 2');
        self::assertSame([...array_map(static fn (int $i): string => "Stan $i", range(1, 99)), 'Stan na Bačvicama'], $this->titles());
        self::assertSame([null, 'true'], [$crawler->filter('a[aria-label="Prethodna stranica"]')->attr('href'), $crawler->filter('a[aria-label="Prethodna stranica"]')->attr('aria-disabled')]);
        self::assertSame('/split?sort=price&page=2', $crawler->filter('a[aria-label="Sljedeća stranica"]')->attr('href'));

        $crawler = $this->client->request('GET', '/split?sort=price&dir=desc&page=2');
        self::assertSelectorTextSame('.pages span', 'Stranica 2 od 2');
        self::assertSame(['Stan bez cijene'], $this->titles());
        self::assertSame('/split?sort=price&dir=desc&page=1', $crawler->filter('a[aria-label="Prethodna stranica"]')->attr('href'));
        self::assertSame([null, 'true'], [$crawler->filter('a[aria-label="Sljedeća stranica"]')->attr('href'), $crawler->filter('a[aria-label="Sljedeća stranica"]')->attr('aria-disabled')]);

        $crawler = $this->client->request('GET', '/split?page=3');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.pages span', 'Stranica 3 od 2');
        self::assertSame([], $this->titles());
        self::assertSame('/split?page=2', $crawler->filter('a[aria-label="Prethodna stranica"]')->attr('href'));

        $this->client->request('GET', '/split?page=0');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheListingOfAnotherCityLinksBackToItsCity(): void
    {
        $crawler = $this->client->request('GET', '/oglas/oglasnik/'.$this->bacvice->externalId);

        self::assertSame('/split', $crawler->selectLink('Svi oglasi')->attr('href'));
        self::assertSame('Bačvice, Split', $this->terms($crawler->filter('dl.facts'))['Kvart']);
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

    public function testEachFilterAloneLeavesOutTheListingsWithoutItsValue(): void
    {
        $this->client->request('GET', '/?max_price=900');
        self::assertSame(['Garsonijera na Trešnjevci', 'Stan u centru'], $this->titles());
        self::assertSelectorTextSame('.masthead > p', '2 oglasa');

        $this->client->request('GET', '/?max_price=500');
        self::assertSame(['Garsonijera na Trešnjevci'], $this->titles());

        $this->client->request('GET', '/?rooms=1');
        self::assertSame(['Stan u centru'], $this->titles());
        self::assertSelectorTextSame('.masthead > p', '1 oglas');

        $this->client->request('GET', '/?private=1');
        self::assertSame(['Garsonijera na Trešnjevci'], $this->titles());
    }

    public function testAllThreeFiltersTogether(): void
    {
        $tresnjevka = $this->tresnjevka->place;
        $response = FetchResponseFactory::createOne();
        $this->listing($tresnjevka, $response, ['title' => 'Privatni trosoban', 'priceEur' => 700, 'rooms' => 3.0, 'privateSeller' => true]);
        $this->listing($tresnjevka, $response, ['title' => 'Privatni skupi', 'priceEur' => 1200, 'rooms' => 3.0, 'privateSeller' => true]);
        $this->listing($tresnjevka, $response, ['title' => 'Agencijski dvosoban', 'priceEur' => 600, 'rooms' => 2.0, 'privateSeller' => false]);

        $this->client->request('GET', '/?max_price=800&rooms=2&private=1');

        self::assertSame(['Privatni trosoban'], $this->titles());
        self::assertSelectorTextSame('.masthead > p', '1 oglas');
    }

    public function testTheFormShowsTheCurrentFilters(): void
    {
        $crawler = $this->client->request('GET', '/?max_price=900&rooms=2&private=1');

        $form = $crawler->filter('form.filters');
        self::assertSame('900', $form->filter('input[name=max_price]')->attr('value'));
        self::assertSame(['2'], $form->filter('select[name=rooms] option[selected]')->each(static fn ($option): ?string => $option->attr('value')));
        self::assertSame(['sve', '1+', '2+', '3+', '4+'], $form->filter('select[name=rooms] option')->each(static fn ($option): string => $option->text()));
        self::assertNotNull($form->filter('input[name=private]')->attr('checked'));
    }

    public function testSubmittingTheFormKeepsTheCityAndTheSortAndGoesToTheFirstPage(): void
    {
        ListingFactory::createMany(101, ['place' => $this->split, 'data' => ListingDataFactory::new(['priceEur' => 500, 'rooms' => 2.0])]);
        $crawler = $this->client->request('GET', '/split?sort=price&dir=desc&page=2');

        $this->client->submit($crawler->selectButton('Filtriraj')->form(['max_price' => '600']));

        self::assertSame('/split', $this->client->getRequest()->getPathInfo());
        self::assertSame(['sort' => 'price', 'dir' => 'desc', 'max_price' => '600', 'rooms' => ''], $this->client->getRequest()->query->all());
        self::assertSelectorTextSame('h1', 'Najam stanova u Splitu');
        self::assertSelectorTextSame('.masthead > p', '101 oglas');
        self::assertSelectorTextSame('.pages span', 'Stranica 1 od 2');
        self::assertNotContains('Stan na Bačvicama', $this->titles());
    }

    public function testSortAndPageLinksKeepTheFilters(): void
    {
        ListingFactory::createMany(101, ['place' => $this->split, 'data' => ListingDataFactory::new(['priceEur' => 500, 'rooms' => 2.0])]);

        $crawler = $this->client->request('GET', '/split?max_price=600&page=2');
        $price = $crawler->filter('thead a')->first();
        self::assertSame('/split?max_price=600&sort=price&dir=asc', $price->attr('href'));
        self::assertSame('/split?max_price=600&page=1', $crawler->filter('a[aria-label="Prethodna stranica"]')->attr('href'));

        $this->client->click($price->link());
        self::assertSelectorTextSame('.masthead > p', '101 oglas');
        self::assertSelectorTextSame('.pages span', 'Stranica 1 od 2');

        $this->client->click($this->client->getCrawler()->filter('a[aria-label="Sljedeća stranica"]')->link());
        self::assertSame(['max_price' => '600', 'sort' => 'price', 'dir' => 'asc', 'page' => '2'], $this->client->getRequest()->query->all());
        self::assertCount(1, $this->titles());
        self::assertNotContains('Stan na Bačvicama', $this->titles());
    }

    public function testAnEmptyOrInvalidPriceOrRoomsIsIgnoredAndAnInvalidPrivateIsNotFound(): void
    {
        foreach (['max_price=&rooms=', 'max_price=-5', 'max_price=abc', 'rooms=abc', 'rooms=0'] as $query) {
            $this->client->request('GET', "/?$query");
            self::assertSame(['Garsonijera na Trešnjevci', 'Stan bez cijene', 'Stan u centru'], $this->titles(), $query);
        }

        $this->client->request('GET', '/?private=abc');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAFilterThatMatchesNothingSaysSo(): void
    {
        $this->client->request('GET', '/?rooms=3');

        self::assertSame([], $this->titles());
        self::assertSelectorTextSame('.masthead > p', '0 oglasa');
        self::assertSelectorTextSame('.notice', 'Nijedan oglas ne odgovara filtrima.');
    }

    public function testARowOpensThePageOfTheListingWithItsDetail(): void
    {
        $this->tresnjevka->observe(
            $this->tresnjevka->place,
            ListingDataFactory::createOne(['externalId' => $this->tresnjevka->externalId, 'url' => $this->tresnjevka->url, 'title' => $this->tresnjevka->title, 'priceEur' => 400, 'areaM2' => 25.0, 'rooms' => 0.0]),
            FetchResponseFactory::createOne(['fetchedAt' => new \DateTimeImmutable('2026-12-14 09:00 UTC')]),
        );
        save(new ListingDetail($this->tresnjevka, new DetailData(
            $this->tresnjevka->externalId,
            description: "Garsonijera blizu tramvaja.\nNema kućnih ljubimaca.",
            photos: ['https://media.oglasnik.hr/2.jpg', 'https://media.oglasnik.hr/3.jpg'],
            attributes: [['label' => 'Namještenost', 'values' => ['namješten']], ['label' => 'Dodatno', 'values' => ['balkon', 'lift']]],
            rooms: 1.0,
        ), FetchResponseFactory::createOne(['fetchedAt' => new \DateTimeImmutable('2026-12-14 09:05 UTC')])));

        $this->client->request('GET', '/');
        $crawler = $this->client->clickLink('Garsonijera na Trešnjevci');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Garsonijera na Trešnjevci');
        self::assertSame('https://oglasnik.hr/stanovi-najam/oglas-2', $crawler->selectLink('Otvori izvorni oglas (Oglasnik)')->attr('href'));
        self::assertSame(
            ['Cijena' => '400 €', 'Prijašnja cijena' => '450 €', 'Površina' => '25 m²', '€/m²' => '16,0', 'Sobe' => '1', 'Kvart' => 'Trešnjevka, Zagreb', 'Izvor' => 'Oglasnik'],
            array_intersect_key($this->terms($crawler->filter('dl.facts')), array_flip(['Cijena', 'Prijašnja cijena', 'Površina', '€/m²', 'Sobe', 'Kvart', 'Izvor'])),
        );
        self::assertSame(['Namještenost' => 'namješten', 'Dodatno' => 'balkon, lift'], $this->terms($crawler->filter('.attributes dl')));
        self::assertSame("Garsonijera blizu tramvaja.<br>\nNema kućnih ljubimaca.", trim($crawler->filter('.description p')->html()));
        self::assertSame(['https://media.oglasnik.hr/2.jpg', 'https://media.oglasnik.hr/3.jpg'], $crawler->filter('.photos img')->each(static fn ($img): ?string => $img->attr('src')));
        self::assertSame(
            ['13. 12. 2026. 21:00 450 €', '14. 12. 2026. 10:00 400 €'],
            $crawler->filter('.prices tr')->each(static fn ($tr): string => $tr->text()),
        );
        self::assertSelectorTextContains('main', 'Detalji dohvaćeni 14. 12. 2026. 10:05.');
        self::assertSelectorTextNotContains('main', 'nisu dohvaćeni');
    }

    public function testAListingWithoutADetailShowsTheListsData(): void
    {
        $crawler = $this->client->request('GET', '/oglas/oglasnik/'.$this->tresnjevka->externalId);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Detalji ovog oglasa nisu dohvaćeni.');
        self::assertSame('garsonijera', $this->terms($crawler->filter('dl.facts'))['Sobe']);
        self::assertSame(['https://media.oglasnik.hr/2.jpg'], $crawler->filter('.photos img')->each(static fn ($img): ?string => $img->attr('src')));
        self::assertCount(0, $crawler->filter('.prices'));
    }

    public function testAGoneListingSaysSo(): void
    {
        save(new ListingDetail(
            $this->tresnjevka,
            new DetailData($this->tresnjevka->externalId, gone: true),
            FetchResponseFactory::createOne(['fetchedAt' => new \DateTimeImmutable('2026-12-14 09:05 UTC')]),
        ));

        $this->client->request('GET', '/oglas/oglasnik/'.$this->tresnjevka->externalId);

        self::assertSelectorTextContains('main', 'Oglas više nije objavljen na izvoru (stanje od 14. 12. 2026. 10:05).');
    }

    public function testAnUnknownListingOrSiteIsNotFound(): void
    {
        $this->client->request('GET', '/oglas/njuskalo/'.$this->tresnjevka->externalId);
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/oglas/oglasnik/1');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/oglas/ebay/'.$this->tresnjevka->externalId);
        self::assertResponseStatusCodeSame(404);
    }

    /** @return array<string, string> */
    private function terms(Crawler $dl): array
    {
        return array_combine(
            $dl->filter('dt')->each(static fn ($dt): string => trim($dt->text())),
            $dl->filter('dd')->each(static fn ($dd): string => trim($dd->text())),
        );
    }

    /** @return list<string> */
    private function titles(): array
    {
        return $this->client->getCrawler()->filter('tbody td:nth-child(2)')->each(static fn ($td): string => $td->text());
    }

    /** @param array<string, mixed> $data */
    private function listing(SourcePlace $place, FetchResponse $response, array $data): Listing
    {
        return ListingFactory::createOne(['place' => $place, 'response' => $response, 'data' => ListingDataFactory::new($data)]);
    }
}
