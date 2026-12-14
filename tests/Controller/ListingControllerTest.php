<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\FetchResponse;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Source\PlaceRef;
use App\Tests\Doctrine\TestSchema;
use App\Tests\Factory\FetchResponseFactory;
use App\Tests\Factory\ListingDataFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Factory\LocationFactory;
use App\Tests\Factory\SourcePlaceFactory;
use App\Tests\Story\ZagrebStory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use function Zenstruck\Foundry\Persistence\save;

final class ListingControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        TestSchema::recreate($em);

        $zagreb = ZagrebStory::oglasnik();
        $centar = save(SourcePlace::discovered($zagreb, new PlaceRef('7510', 'Centar')));
        $tresnjevka = SourcePlaceFactory::createOne(['name' => 'Trešnjevka', 'parent' => $zagreb, 'location' => LocationFactory::new(['kind' => LocationKind::District, 'parent' => ZagrebStory::city()])]);
        $osijek = SourcePlaceFactory::createOne(['location' => LocationFactory::new(['kind' => LocationKind::City, 'name' => 'Osijek', 'parent' => LocationFactory::new()])]);
        $earlier = FetchResponseFactory::createOne(['fetchedAt' => new \DateTimeImmutable('2026-12-13 08:00 UTC')]);
        $later = FetchResponseFactory::createOne(['fetchedAt' => new \DateTimeImmutable('2026-12-13 20:00 UTC')]);
        $this->listing($centar, $earlier, ['title' => 'Stan u centru', 'priceEur' => 900]);
        $this->listing($tresnjevka, $later, [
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
        $this->listing($zagreb, $later, ['title' => 'Stan bez cijene', 'priceEur' => null, 'floor' => 101.0, 'floorTo' => 101.0, 'bumpedAt' => new \DateTimeImmutable('2026-12-13 07:00 UTC')]);
        $this->listing($osijek, $later, ['title' => 'Stan u Osijeku']);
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

    /** @param array<string, mixed> $data */
    private function listing(SourcePlace $place, FetchResponse $response, array $data): void
    {
        ListingFactory::createOne(['place' => $place, 'response' => $response, 'data' => ListingDataFactory::new($data)]);
    }
}
