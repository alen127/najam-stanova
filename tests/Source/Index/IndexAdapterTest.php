<?php

declare(strict_types=1);

namespace App\Tests\Source\Index;

use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\LocationPrecision;
use App\Entity\SourcePlace;
use App\Source\Index\IndexAdapter;
use App\Source\Index\TurboStream;
use App\Source\ListingData;
use App\Source\ParsedPage;
use App\Source\PlaceRef;
use App\Source\RawResponse;
use App\Source\Source;
use App\Source\SourceBlocked;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\JsonStreamer\StreamReaderInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** The fixtures are responses that Index sent on 13 December 2026, saved as they came. */
final class IndexAdapterTest extends KernelTestCase
{
    private const string FIXTURES = __DIR__.'/../../fixtures/index/';
    private const string ZAGREB = '056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb';
    private const string SEARCH = 'https://www.index.hr/oglasi/nekretnine/najam-stanova/pretraga.data?searchQuery=';
    private const string ZAGREB_PATH = 'https://www.index.hr/oglasi/nekretnine/najam-stanova/grad-zagreb/pretraga.data?searchQuery=';
    private const string QUERY = '%7B%22category%22%3A%22najam-stanova%22%2C%22module%22%3A%22nekretnine%22%2C%22includeCountyIds%22%3A%5B%22056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb%22%5D%2C%22sortOption%22%3A4';

    /**
     * Sorted by newest, Zagreb's page 1 is all promoted ads, and page 2 starts with the last three of them. The counts
     * are those of the fields that prototype/inventory.php reads, counted in the same responses.
     */
    public function testZagrebsFirstTwoPagesGiveTheFieldsTheSiteFills(): void
    {
        $first = self::parse('zagreb.data', self::zagreb());
        $second = self::parse('zagreb-page-2.data', self::zagreb());

        self::assertSame([[], [], false, false], [$first->skipped, $second->skipped, $first->last, $second->last]);
        self::assertSame([
            'all' => [24, 24],
            'two places' => [24, 24],
            'price' => [24, 24],
            'previous price' => [3, 9],
            'area' => [24, 24],
            'rooms' => [24, 24],
            'floor' => [0, 0],
            'point' => [24, 24],
            'exact point' => [4, 1],
            'photo' => [24, 24],
            'published' => [24, 9],
            'private' => [23, 12],
            'promoted' => [24, 3],
        ], array_map(static fn (\Closure $has): array => [
            \count(array_filter($first->items, $has)),
            \count(array_filter($second->items, $has)),
        ], [
            'all' => static fn (): bool => true,
            'two places' => static fn (ListingData $d): bool => 2 === \count($d->places),
            'price' => static fn (ListingData $d): bool => null !== $d->priceEur,
            'previous price' => static fn (ListingData $d): bool => null !== $d->previousPriceEur,
            'area' => static fn (ListingData $d): bool => null !== $d->areaM2,
            'rooms' => static fn (ListingData $d): bool => null !== $d->rooms,
            'floor' => static fn (ListingData $d): bool => null !== $d->floor,
            'point' => static fn (ListingData $d): bool => null !== $d->lat,
            'exact point' => static fn (ListingData $d): bool => LocationPrecision::Exact === $d->precision,
            'photo' => static fn (ListingData $d): bool => null !== $d->photoUrl,
            'published' => static fn (ListingData $d): bool => null !== $d->publishedAt,
            'private' => static fn (ListingData $d): bool => $d->privateSeller,
            'promoted' => static fn (ListingData $d): bool => $d->promoted,
        ]));
    }

    public function testARenewedListingHasItsDistrictAndSettlementAndNoFirstPublication(): void
    {
        $page = self::parse('zagreb-page-2.data', self::zagreb());

        self::assertEquals(new ListingData(
            externalId: '7324870',
            url: 'https://www.index.hr/oglasi/nekretnine/najam-stanova/oglas/stan-najam-zagreb-mlinovi-namjesten-82-20m2/7324870',
            title: 'Stan najam, Zagreb (Mlinovi), namješten, 82,20m2',
            places: [new PlaceRef('7627f4af-1d89-4712-b042-e146f95bfcbc', 'Podsljeme'), new PlaceRef('e0c84777-03ba-420a-8f0a-0a7468d7451c', 'Gračani')],
            priceEur: 1000,
            previousPriceEur: 1200,
            areaM2: 69.66,
            rooms: 3.0,
            floor: null,
            floorTo: null,
            lat: 45.841598985364,
            lon: 15.973550264526,
            precision: LocationPrecision::Approximate,
            privateSeller: false,
            photoUrl: 'https://www.index.hr/oglasi/api/image/direct/d2e7994e-f5db-443d-9ed3-4156410b7bb7/2186d846-c0bb-4fc9-9a25-2fcffe4ac7e8.jpg',
            publishedAt: null,
            bumpedAt: new \DateTimeImmutable('2026-12-13T20:00:11.248Z'),
            promoted: false,
        ), $page->items[5]);
    }

    public function testARentForAnotherPeriodThanAMonthHasNoPrice(): void
    {
        $page = self::parseChanged('zagreb-page-2.data', 5, ['rentPriceType' => 2]);

        self::assertSame([null, null], [$page->items[5]->priceEur, $page->items[5]->previousPriceEur]);
        self::assertSame(1000, self::parse('zagreb-page-2.data', self::zagreb())->items[5]->priceEur);
    }

    public function testAPointOutsideCroatiaAndPlaceholderNumbersAreNull(): void
    {
        $page = self::parseChanged('zagreb-page-2.data', 5, ['latitude' => 1, 'longitude' => 1, 'price' => 1, 'summary' => ['area' => 1, 'numberOfRooms' => null]]);

        $item = $page->items[5];
        self::assertSame([null, null, null, null, null, null], [$item->lat, $item->lon, $item->precision, $item->priceEur, $item->areaM2, $item->rooms]);
    }

    public function testAnAdWithAFieldOfAnotherTypeIsSkippedAndTheFieldIsNamed(): void
    {
        $page = self::parseChanged('zagreb-page-2.data', 5, ['legalEntity' => 'yes']);

        self::assertCount(23, $page->items);
        self::assertNotContains('7324870', array_map(static fn (ListingData $d): string => $d->externalId, $page->items));
        self::assertCount(1, $page->skipped);
        self::assertStringStartsWith('ad 6 of the page: ', $page->skipped[0]);
        self::assertStringContainsString('App\Source\Index\Ad::$legalEntity', $page->skipped[0]);
    }

    public function testAnAdWithoutASettlementIsKeptInItsDistrict(): void
    {
        $page = self::parseChanged('zagreb-page-2.data', 5, ['settlementId' => null, 'settlementName' => null]);

        self::assertSame([], $page->skipped);
        self::assertCount(24, $page->items);
        self::assertCount(1, $page->items[5]->places);
    }

    public function testThePageOfOsijekParsedAsZagrebGivesNoListingAndNamesEveryRefusedRecord(): void
    {
        $page = self::parse('osijek.data', self::zagreb());

        self::assertSame([], $page->items);
        self::assertCount(24, $page->skipped);
        self::assertStringContainsString('not in the place that was searched', $page->skipped[0]);
    }

    public function testACitySearchKeepsTheSettlementAndItsLastPageIsMarkedLast(): void
    {
        $split = new SourcePlace(Source::Index, '191f5ede-cf31-4c40-b353-257a9061462e', 'Splitsko-dalmatinska', null, self::county());
        $makarska = new SourcePlace(Source::Index, '3dd91f94-17fa-46a6-a67b-dd8930557305', 'Makarska', $split, self::county());

        $page = self::parse('makarska.data', $makarska);

        self::assertCount(8, $page->items);
        self::assertTrue($page->last);
        self::assertEquals([new PlaceRef('6dd65e24-b049-4b02-991d-0db08b0206ac', 'Makarska')], $page->items[0]->places);
        self::assertSame([null, 7], [$page->items[1]->areaM2, \count(array_filter($page->items, static fn (ListingData $d): bool => null !== $d->photoUrl))]);
    }

    public function testABlockPageThrowsSourceBlocked(): void
    {
        $block = new RawResponse(self::ZAGREB_PATH.self::QUERY.'%7D', 403, ['content-type' => ['text/html; charset=UTF-8']], '<!DOCTYPE html><title>Just a moment...</title>');

        $this->expectException(SourceBlocked::class);
        $this->expectExceptionMessage('HTTP 403, text/html; charset=UTF-8');
        self::adapter()->parse($block, self::zagreb());
    }

    public function testAnHtmlPageWithStatus200IsABlockToo(): void
    {
        $challenge = new RawResponse(self::ZAGREB_PATH.self::QUERY.'%7D', 200, ['content-type' => ['text/html']], '<!DOCTYPE html><title>Just a moment...</title>');

        $this->expectException(SourceBlocked::class);
        self::adapter()->parse($challenge, self::zagreb());
    }

    public function testARedirectIsAPageWithoutListings(): void
    {
        $redirect = new RawResponse(self::SEARCH.self::QUERY.'%7D', 202, [], (string) file_get_contents(self::FIXTURES.'zagreb-redirect.data'));

        self::assertEquals(new ParsedPage([], false), self::adapter()->parse($redirect, self::zagreb()));
    }

    public function testTheFirstPageFollowsTheRedirectOnceAndTheNextPagesGoToThePathOfThePlace(): void
    {
        $requests = [];
        $answers = [
            new MockResponse((string) file_get_contents(self::FIXTURES.'zagreb-redirect.data'), ['http_code' => 202]),
            new MockResponse((string) file_get_contents(self::FIXTURES.'zagreb.data')),
            new MockResponse((string) file_get_contents(self::FIXTURES.'zagreb-page-2.data')),
        ];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$answers): MockResponse {
            $requests[] = [$method, $url, $options['max_redirects']];

            return array_shift($answers) ?? throw new \LogicException("No answer for $url.");
        });
        $limiter = self::limiter(3);
        $adapter = self::adapter($client, $limiter);

        $first = $adapter->fetchPage(self::zagreb(), 1);
        $second = $adapter->fetchPage(self::zagreb(), 2);

        self::assertSame([
            ['GET', self::SEARCH.self::QUERY.'%7D', 0],
            ['GET', self::ZAGREB_PATH.self::QUERY.'%7D', 0],
            ['GET', self::ZAGREB_PATH.self::QUERY.'%2C%22page%22%3A2%7D', 0],
        ], $requests);
        self::assertSame([self::ZAGREB_PATH.self::QUERY.'%7D', 200], [$first->url, $first->status]);
        self::assertSame([self::SEARCH.self::QUERY.'%7D', 202], [$first->redirectedFrom?->url, $first->redirectedFrom?->status]);
        self::assertNull($second->redirectedFrom);
        self::assertFalse($limiter->create()->consume()->isAccepted(), 'Each of the three requests took a token of the limiter.');
        self::assertCount(24, $adapter->parse($first, self::zagreb())->items);
    }

    private static function adapter(HttpClientInterface $client = new MockHttpClient(), ?RateLimiterFactoryInterface $limiter = null): IndexAdapter
    {
        return new IndexAdapter($client, self::getContainer()->get(StreamReaderInterface::class), new ArrayAdapter(), $limiter ?? self::limiter());
    }

    private static function limiter(?int $tokens = null): RateLimiterFactoryInterface
    {
        return new RateLimiterFactory(['id' => 'index_request'] + (null === $tokens ? ['policy' => 'no_limit'] : ['policy' => 'token_bucket', 'limit' => $tokens, 'rate' => ['interval' => '1 hour']]), new InMemoryStorage());
    }

    private static function parse(string $fixture, SourcePlace $place): ParsedPage
    {
        return self::adapter()->parse(new RawResponse(self::ZAGREB_PATH.self::QUERY.'%7D', 200, [], (string) file_get_contents(self::FIXTURES.$fixture)), $place);
    }

    /** @param array<string, mixed> $fields */
    private static function parseChanged(string $fixture, int $ad, array $fields): ParsedPage
    {
        /** @var array{'routes/seo-page': array{data: array{data: array{listing: array{ads: list<array<string, mixed>>}}}}} $data */
        $data = TurboStream::decode((string) file_get_contents(self::FIXTURES.$fixture));
        $data['routes/seo-page']['data']['data']['listing']['ads'][$ad] = $fields + $data['routes/seo-page']['data']['data']['listing']['ads'][$ad];

        return self::adapter()->parse(new RawResponse(self::ZAGREB_PATH.self::QUERY.'%7D', 200, [], self::turboStream($data)), self::zagreb());
    }

    private static function turboStream(mixed $data): string
    {
        $values = [];
        $add = static function (mixed $value) use (&$add, &$values): int {
            $index = \count($values);
            $values[] = null;
            if (\is_array($value) && array_is_list($value)) {
                $values[$index] = array_map($add, $value);
            } elseif (\is_array($value)) {
                $object = [];
                foreach ($value as $key => $item) {
                    $object['_'.$add((string) $key)] = $add($item);
                }
                $values[$index] = (object) $object;
            } else {
                $values[$index] = $value;
            }

            return $index;
        };
        $add($data);

        return json_encode($values, \JSON_THROW_ON_ERROR);
    }

    private static function zagreb(): SourcePlace
    {
        return new SourcePlace(Source::Index, self::ZAGREB, 'Grad Zagreb', null, self::county(), watched: true);
    }

    private static function county(): Location
    {
        return new Location(LocationKind::County, 'Grad Zagreb', 'osm:r1006');
    }
}
