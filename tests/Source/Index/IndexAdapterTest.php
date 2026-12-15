<?php

declare(strict_types=1);

namespace App\Tests\Source\Index;

use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\LocationPrecision;
use App\Entity\SourcePlace;
use App\Source\DeadlineReachedException;
use App\Source\DetailData;
use App\Source\Index\IndexAdapter;
use App\Source\Index\TurboStream;
use App\Source\ListingData;
use App\Source\ParsedPage;
use App\Source\PlaceRef;
use App\Source\RawResponse;
use App\Source\Source;
use App\Source\SourceBlockedException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\JsonStreamer\StreamReaderInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The fixtures are responses that Index sent on 13 and 14 December 2026, saved as they came. In the detail of
 * 7705703 the seller's name, id and registration are made up.
 */
final class IndexAdapterTest extends KernelTestCase
{
    private const string FIXTURES = __DIR__.'/../../fixtures/index/';
    private const string ZAGREB = '056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb';
    private const string SEARCH = 'https://www.index.hr/oglasi/nekretnine/najam-stanova/pretraga.data?searchQuery=';
    private const string ZAGREB_PATH = 'https://www.index.hr/oglasi/nekretnine/najam-stanova/grad-zagreb/pretraga.data?searchQuery=';
    private const string QUERY = '%7B%22category%22%3A%22najam-stanova%22%2C%22module%22%3A%22nekretnine%22%2C%22includeCountyIds%22%3A%5B%22056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb%22%5D%2C%22sortOption%22%3A4';
    private const string DETAIL = 'https://www.index.hr/oglasi/nekretnine/najam-stanova/oglas/sveti-duh-120-m2-dvoetazni-stan-garaza/7705703';
    private const string STALE = 'https://www.index.hr/oglasi/nekretnine/najam-stanova/oglas/najam-stan-3-sobni/7733347';
    private const string RENAMED = 'https://www.index.hr/oglasi/nekretnine/najam-stanova/oglas/najam-stan-3-sobni-grad-zagreb-pescenica-zitnjak-vukomerec/7733347';

    /**
     * Sorted by newest, Zagreb's page 1 is all promoted ads, and page 2 starts with the last three of them.
     */
    public function testZagrebsFirstTwoPagesGiveTheFieldsTheSiteFills(): void
    {
        $first = self::parse('zagreb.data', self::zagreb());
        $second = self::parse('zagreb-page-2.data', self::zagreb());

        self::assertSame([[], [], false, false], [$first->skipped, $second->skipped, $first->isLastPage, $second->isLastPage]);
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
            \count(array_filter($first->listings, $has)),
            \count(array_filter($second->listings, $has)),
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
        ), $page->listings[5]);
    }

    public function testARentForAnotherPeriodThanAMonthHasNoPrice(): void
    {
        $page = self::parseChanged('zagreb-page-2.data', 5, ['rentPriceType' => 2]);

        self::assertSame([null, null], [$page->listings[5]->priceEur, $page->listings[5]->previousPriceEur]);
        self::assertSame(1000, self::parse('zagreb-page-2.data', self::zagreb())->listings[5]->priceEur);
    }

    public function testAPointOutsideCroatiaAndPlaceholderNumbersAreNull(): void
    {
        $page = self::parseChanged('zagreb-page-2.data', 5, ['latitude' => 1, 'longitude' => 1, 'price' => 1, 'summary' => ['area' => 1, 'numberOfRooms' => null]]);

        $item = $page->listings[5];
        self::assertSame([null, null, null, null, null, null], [$item->lat, $item->lon, $item->precision, $item->priceEur, $item->areaM2, $item->rooms]);
    }

    public function testAnAdWithAFieldOfAnotherTypeIsSkippedAndTheFieldIsNamed(): void
    {
        $page = self::parseChanged('zagreb-page-2.data', 5, ['legalEntity' => 'yes']);

        self::assertCount(23, $page->listings);
        self::assertNotContains('7324870', array_map(static fn (ListingData $d): string => $d->externalId, $page->listings));
        self::assertCount(1, $page->skipped);
        self::assertStringStartsWith('ad 6 of the page: ', $page->skipped[0]);
        self::assertStringContainsString('App\Source\Index\Json\Ad::$legalEntity', $page->skipped[0]);
    }

    public function testAnAdWithoutASettlementIsKeptInItsDistrict(): void
    {
        $page = self::parseChanged('zagreb-page-2.data', 5, ['settlementId' => null, 'settlementName' => null]);

        self::assertSame([], $page->skipped);
        self::assertCount(24, $page->listings);
        self::assertCount(1, $page->listings[5]->places);
    }

    public function testThePageOfOsijekParsedAsZagrebGivesNoListingAndNamesEveryRefusedRecord(): void
    {
        $page = self::parse('osijek.data', self::zagreb());

        self::assertSame([], $page->listings);
        self::assertCount(24, $page->skipped);
        self::assertStringContainsString('not in the place that was searched', $page->skipped[0]);
    }

    public function testACitySearchKeepsTheSettlementAndItsLastPageIsMarkedLast(): void
    {
        $split = new SourcePlace(Source::Index, '191f5ede-cf31-4c40-b353-257a9061462e', 'Splitsko-dalmatinska', null, self::county());
        $makarska = new SourcePlace(Source::Index, '3dd91f94-17fa-46a6-a67b-dd8930557305', 'Makarska', $split, self::county());

        $page = self::parse('makarska.data', $makarska);

        self::assertCount(8, $page->listings);
        self::assertTrue($page->isLastPage);
        self::assertEquals([new PlaceRef('6dd65e24-b049-4b02-991d-0db08b0206ac', 'Makarska')], $page->listings[0]->places);
        self::assertSame([null, 7], [$page->listings[1]->areaM2, \count(array_filter($page->listings, static fn (ListingData $d): bool => null !== $d->photoUrl))]);
    }

    public function testABlockPageThrowsSourceBlockedException(): void
    {
        $block = new RawResponse(self::ZAGREB_PATH.self::QUERY.'%7D', 403, ['content-type' => ['text/html; charset=UTF-8']], '<!DOCTYPE html><title>Just a moment...</title>');

        $this->expectException(SourceBlockedException::class);
        $this->expectExceptionMessage('HTTP 403, text/html; charset=UTF-8');
        self::adapter()->parse($block, self::zagreb());
    }

    public function testAnHtmlPageWithStatus200IsABlockToo(): void
    {
        $challenge = new RawResponse(self::ZAGREB_PATH.self::QUERY.'%7D', 200, ['content-type' => ['text/html']], '<!DOCTYPE html><title>Just a moment...</title>');

        $this->expectException(SourceBlockedException::class);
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
        self::assertCount(24, $adapter->parse($first, self::zagreb())->listings);
    }

    public function testADetailRequestAsksForThePathOfTheListingWithDataAndEndsByTheDeadline(): void
    {
        $requests = [];
        $client = self::recording($requests, new MockResponse((string) file_get_contents(self::FIXTURES.'detail-7705703.data')));
        $clock = new MockClock('2026-12-14 20:00:00 UTC');

        $response = self::adapter($client, clock: $clock)->fetchDetail('7705703', self::DETAIL, $clock->now()->modify('+10 minutes'));

        self::assertSame([['GET', self::DETAIL.'.data', 0, 600.0]], $requests);
        self::assertSame([self::DETAIL.'.data', 200, null], [$response->url, $response->status, $response->redirectedFrom]);
    }

    public function testARequestHasTheHeadersOfTheFetchOfFirefox(): void
    {
        $mock = new MockResponse((string) file_get_contents(self::FIXTURES.'detail-7705703.data'));
        $clock = new MockClock('2026-12-14 20:00:00 UTC');

        self::adapter(new MockHttpClient($mock), clock: $clock)->fetchDetail('7705703', self::DETAIL, $clock->now()->modify('+10 minutes'));

        $headers = (array) $mock->getRequestOptions()['headers'];
        self::assertContains('User-Agent: Mozilla/5.0 (X11; Linux x86_64; rv:153.0) Gecko/20100101 Firefox/153.0', $headers);
        self::assertContains('Accept: */*', $headers, 'What the page script of the site asks for with fetch().');
        self::assertContains('Accept-Language: hr-HR,hr;q=0.8,en-US;q=0.5,en;q=0.3', $headers);
    }

    public function testAStaleSlugIsFollowedOnceAndTheFirstAnswerIsKept(): void
    {
        $requests = [];
        $client = self::recording(
            $requests,
            new MockResponse((string) file_get_contents(self::FIXTURES.'detail-redirect-7733347.data'), ['http_code' => 202]),
            new MockResponse('[]'),
        );
        $clock = new MockClock('2026-12-14 20:00:00 UTC');

        $response = self::adapter($client, clock: $clock)->fetchDetail('7733347', self::STALE, $clock->now()->modify('+2 minutes'));

        self::assertSame([['GET', self::STALE.'.data', 0, 120.0], ['GET', self::RENAMED.'.data', 0, 120.0]], $requests);
        self::assertSame([self::RENAMED.'.data', self::STALE.'.data', 202], [$response->url, $response->redirectedFrom?->url, $response->redirectedFrom?->status]);
        self::assertNull(self::adapter()->parseDetail($response->redirectedFrom ?? throw new \LogicException('The first answer is kept.'), '7733347'));
    }

    public function testASecondRedirectOfADetailThrows(): void
    {
        $redirect = (string) file_get_contents(self::FIXTURES.'detail-redirect-7733347.data');
        $requests = [];
        $client = self::recording($requests, new MockResponse($redirect, ['http_code' => 202]), new MockResponse($redirect, ['http_code' => 202]));
        $clock = new MockClock('2026-12-14 20:00:00 UTC');

        $this->expectException(\UnexpectedValueException::class);
        self::adapter($client, clock: $clock)->fetchDetail('7733347', self::STALE, $clock->now()->modify('+10 minutes'));
    }

    public function testADetailSendsNothingForAnAddressOfAnotherSiteOrAfterTheDeadline(): void
    {
        $requests = [];
        $clock = new MockClock('2026-12-14 20:00:00 UTC');
        $adapter = self::adapter(self::recording($requests), clock: $clock);

        foreach ([
            [\InvalidArgumentException::class, 'https://www.index.hr/oglasinekretnine/7705703', '+10 minutes'],
            [DeadlineReachedException::class, self::DETAIL, '+29 seconds'],
        ] as [$exception, $url, $deadline]) {
            try {
                $adapter->fetchDetail('7705703', $url, $clock->now()->modify($deadline));
                self::fail("$url by $deadline is refused.");
            } catch (\Exception $e) {
                self::assertInstanceOf($exception, $e);
            }
        }
        self::assertSame([], $requests);
    }

    public function testADetailGivesTheFloorTheFirstPublicationAndTheFormsAttributesByTheirMatchedTitles(): void
    {
        $detail = self::detail((string) file_get_contents(self::FIXTURES.'detail-7705703.data'));

        self::assertSame([4.0, 4.0, null, null], [$detail->floor, $detail->floorTo, $detail->rooms, $detail->lat]);
        self::assertEquals(new \DateTimeImmutable('2026-12-01T05:12:48.128Z'), $detail->publishedAt);
        self::assertFalse($detail->gone);
        self::assertStringStartsWith('Veliki, komforni stan na Svetom Duhu', $detail->description ?? '');
        self::assertCount(11, $detail->photos);
        self::assertSame('https://www.index.hr/oglasi/api/image/direct/00000000-0000-4000-8000-000000000001/0e0dc535-0243-40da-ac67-c97d838a538e.jpg', $detail->photos[0]);
        self::assertSame([
            'Godina izgradnje' => ['1993'],
            'Tip stana' => ['U stambenoj zgradi'],
            'Broj etaža stana' => ['Dvoetažni'],
            'Namještenost' => ['Potpuna'],
            'Broj kupaonica s WC-om' => ['2'],
            'Broj WC-a' => ['2'],
            'Površina balkona u m2' => ['5 m2'],
            'Površina terase u m2' => ['12 m2'],
            'Stanje stana' => ['Useljivo, u dobrom stanju'],
            'Godina zadnje renovacije' => ['2026'],
            'Kućni ljubimci dobrodošli' => ['Da'],
            'Sustav grijanja' => ['Etažno plinsko centralno'],
            'Gradski plin' => ['Da'],
            'Gradski vodovod' => ['Da'],
            'Gradska kanalizacija' => ['Da'],
            'Energetski razred' => ['A'],
            'Dodatne karakteristike grijanja' => ['Klima uređaj'],
            'Dozvole i potvrde' => ['Vlasnički list'],
            'Kupaonica' => ['Kada'],
            'Sigurnost' => ['Protuprovalna vrata'],
            'Balkon/Lođa/Terasa' => ['Balkon', 'Terasa'],
            'Ostali objekti i površine' => ['Spremište/šupa'],
            'Vrsta parkinga' => ['Garaža'],
            'Fiksna cijena' => ['Ne'],
            'Agencijska provizija' => ['Ne naplaćuje se'],
            'Iznos pologa' => ['1650 €'],
            'Prosječni iznos režija' => ['200 €'],
        ], array_column($detail->attributes, 'values', 'label'));
        self::assertStringNotContainsString('Ana Izmišljena', json_encode($detail->attributes, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    public function testAFalseFlagAValueThatNoOptionMatchesAndTheFieldsAColumnShowsGiveNoAttribute(): void
    {
        $original = self::detail((string) file_get_contents(self::FIXTURES.'detail-7705703.data'));

        $changed = self::detail(self::changedDetail([
            'viewViaVideoCall' => false,
            'numberOfFloors' => 5,
            'floorPosition' => 6,
            'propertyCode' => 'AG-123',
            'furnishing' => 9,
            'heatingSystem' => [8, 99],
            'flatFloorPosition' => 31,
        ]));

        $labels = array_column($changed->attributes, 'label');
        self::assertSame(array_values(array_diff(array_column($original->attributes, 'label'), ['Namještenost'])), $labels);
        self::assertSame(['Etažno plinsko centralno'], array_column($changed->attributes, 'values', 'label')['Sustav grijanja']);
        self::assertSame([-1.0, -1.0], [$changed->floor, $changed->floorTo]);
    }

    public function testADetailWithoutAFloorOrADescriptionKeepsBothNull(): void
    {
        $detail = self::detail(self::changedDetail(['flatFloorPosition' => null, 'description' => " \n"]));

        self::assertSame([null, null, null], [$detail->floor, $detail->floorTo, $detail->description]);
    }

    public function testARemovedAdIsGoneAndARedirectIsNoDetail(): void
    {
        $gone = new RawResponse(self::DETAIL.'.data', 404, ['content-type' => ['text/x-script; charset=utf-8']], (string) file_get_contents(self::FIXTURES.'detail-gone-7727451.data'));
        $redirect = new RawResponse(self::STALE.'.data', 202, [], (string) file_get_contents(self::FIXTURES.'detail-redirect-7733347.data'));

        self::assertEquals(new DetailData('7727451', gone: true), self::adapter()->parseDetail($gone, '7727451'));
        self::assertNull(self::adapter()->parseDetail($redirect, '7733347'));
    }

    public function testAnHtmlPageOrA403Or429IsABlockAndAnotherStatusIsNotAKnownAnswer(): void
    {
        $turboStream = (string) file_get_contents(self::FIXTURES.'detail-gone-7727451.data');
        $answers = [
            'HTML 200' => [200, '<!DOCTYPE html><title>Just a moment...</title>', SourceBlockedException::class],
            'turbo-stream 403' => [403, $turboStream, SourceBlockedException::class],
            'turbo-stream 429' => [429, $turboStream, SourceBlockedException::class],
            'turbo-stream 500' => [500, $turboStream, \UnexpectedValueException::class],
            '404 without adNotFound' => [404, (string) file_get_contents(self::FIXTURES.'turbo-stream-sample.data'), \UnexpectedValueException::class],
        ];

        foreach ($answers as $answer => [$status, $body, $exception]) {
            try {
                self::adapter()->parseDetail(new RawResponse(self::DETAIL.'.data', $status, [], $body), '7705703');
                self::fail("$answer is not a detail.");
            } catch (\Exception $e) {
                self::assertInstanceOf($exception, $e, $answer);
            }
        }
    }

    public function testAnAdInAStatusThatNoSampleHasIsNotAKnownAnswer(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The ad has the unknown status 3.');
        self::detail(self::changedDetail(['status' => 3]));
    }

    public function testTheDetailOfAnotherListingThrows(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The detail is of listing 7705703, not of 7705704.');
        self::adapter()->parseDetail(new RawResponse(self::DETAIL.'.data', 200, [], (string) file_get_contents(self::FIXTURES.'detail-7705703.data')), '7705704');
    }

    private static function adapter(HttpClientInterface $client = new MockHttpClient(), ?RateLimiterFactoryInterface $limiter = null, ClockInterface $clock = new MockClock()): IndexAdapter
    {
        return new IndexAdapter($client, self::getContainer()->get(StreamReaderInterface::class), new ArrayAdapter(), $limiter ?? self::limiter(), $clock);
    }

    /** @param list<array{string, string, int, ?float}> $requests the method, the URL, max_redirects and max_duration of each request */
    private static function recording(array &$requests, MockResponse ...$answers): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$answers): MockResponse {
            $requests[] = [$method, $url, $options['max_redirects'], $options['max_duration'] ?? null];

            return array_shift($answers) ?? throw new \LogicException("No answer for $url.");
        });
    }

    private static function detail(string $body): DetailData
    {
        return self::adapter()->parseDetail(new RawResponse(self::DETAIL.'.data', 200, [], $body), '7705703') ?? throw new \LogicException('A 200 is a detail.');
    }

    /** @param array<string, mixed> $fields */
    private static function changedDetail(array $fields): string
    {
        /** @var array{'routes/ad-detail': array{data: array{ad: array<string, mixed>}}} $data */
        $data = TurboStream::decode((string) file_get_contents(self::FIXTURES.'detail-7705703.data'));
        $data['routes/ad-detail']['data']['ad'] = $fields + $data['routes/ad-detail']['data']['ad'];

        return self::turboStream($data);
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
