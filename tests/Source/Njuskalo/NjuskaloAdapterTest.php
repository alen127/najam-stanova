<?php

declare(strict_types=1);

namespace App\Tests\Source\Njuskalo;

use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Source\ListingData;
use App\Source\Njuskalo\NjuskaloAdapter;
use App\Source\ParsedPage;
use App\Source\PlaceRef;
use App\Source\RawResponse;
use App\Source\Source;
use App\Source\SourceBlocked;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\JsonStreamer\Exception\UnexpectedValueException;
use Symfony\Component\JsonStreamer\StreamReaderInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** The fixtures are ad-browse pages that Njuškalo's app API sent on 13 December 2026, saved as they came. */
final class NjuskaloAdapterTest extends KernelTestCase
{
    private const string FIXTURES = __DIR__.'/../../fixtures/njuskalo/';
    private const array JSON = ['content-type' => ['application/vnd.api+json']];

    public function testTheZagrebPagesGiveThirtyListingsEachWithTheFieldsTheSiteFills(): void
    {
        $count = static fn (ParsedPage $page): array => [
            'all' => \count($page->items),
            'two places' => self::matching($page, static fn (ListingData $d): bool => 2 === \count($d->places)),
            'price' => self::matching($page, static fn (ListingData $d): bool => null !== $d->priceEur),
            'area' => self::matching($page, static fn (ListingData $d): bool => null !== $d->areaM2),
            'rooms' => self::matching($page, static fn (ListingData $d): bool => null !== $d->rooms),
            'floor' => self::matching($page, static fn (ListingData $d): bool => null !== $d->floor),
            'photo' => self::matching($page, static fn (ListingData $d): bool => null !== $d->photoUrl),
            'published' => self::matching($page, static fn (ListingData $d): bool => null !== $d->publishedAt),
            'private' => self::matching($page, static fn (ListingData $d): bool => $d->privateSeller),
            'promoted' => self::matching($page, static fn (ListingData $d): bool => $d->promoted),
        ];
        $first = self::parse('zagreb.json', self::zagreb());
        $second = self::parse('zagreb-page-2.json', self::zagreb());

        self::assertSame([[], [], false, false], [$first->skipped, $second->skipped, $first->last, $second->last]);
        // The counts of `php prototype/inventory.php njuskalo-app` for the same responses: highlights.livingArea,
        // abstract.floor, user.isAdOwnerResidentialSeller. Page 2 has one floor more, "Penthouse", which the
        // inventory does not count as a floor. Rooms are a guess from the title, except one "Soba: 4+" on page 1.
        self::assertSame([
            ['all' => 30, 'two places' => 30, 'price' => 30, 'area' => 30, 'rooms' => 23, 'floor' => 30, 'photo' => 30, 'published' => 30, 'private' => 6, 'promoted' => 0],
            ['all' => 30, 'two places' => 30, 'price' => 30, 'area' => 30, 'rooms' => 15, 'floor' => 30, 'photo' => 30, 'published' => 30, 'private' => 16, 'promoted' => 0],
        ], [$count($first), $count($second)]);
    }

    public function testAListingIsReadWithItsUserAndPhotoFromTheIncludedResourcesAndThePlacesByName(): void
    {
        $page = self::parse('zagreb.json', self::zagreb());

        self::assertEquals(new ListingData(
            externalId: '52628877',
            url: 'https://www.njuskalo.hr/nekretnine/stan-zagreb-ferenscica-68.00-m2-oglas-52628877',
            title: 'NOVI STAN (2026), Ivekovićeva ulica, PRVI NAJAM 68m2 - 950 EUR-a',
            places: [new PlaceRef(null, 'Peščenica - Žitnjak'), new PlaceRef(null, 'Donje Svetice')],
            priceEur: 950,
            previousPriceEur: null,
            areaM2: 65.0,
            rooms: null,
            floor: 6.0,
            floorTo: 6.0,
            lat: null,
            lon: null,
            precision: null,
            privateSeller: true,
            photoUrl: 'https://www.njuskalo.hr/image-big/nekretnine/stan-zagreb-ferenscica-68.00-m2-slika-294143866.jpg',
            publishedAt: new \DateTimeImmutable('2026-12-02 10:35:08 UTC'),
            bumpedAt: new \DateTimeImmutable('2026-12-13 20:58:05 UTC'),
            promoted: false,
        ), $page->items[0]);
    }

    public function testTheRoomCountOfTheCardWinsOverTheTitle(): void
    {
        $page = self::parse('zagreb.json', self::zagreb());

        $ad = array_values(array_filter($page->items, static fn (ListingData $d): bool => '52132542' === $d->externalId))[0];
        self::assertSame(['NAJAM STANA, TREŠNJEVKA, KRANJČEVIĆEVA, 4S, 138 m2, lift, parking', 4.0], [$ad->title, $ad->rooms]);
    }

    public function testBelowACityOnlyTheSettlementIsAPlace(): void
    {
        $page = self::parse('osijek.json', self::osijek('1451', 'Osijek'));

        self::assertCount(30, $page->items);
        self::assertSame([], $page->skipped);
        self::assertEquals([new PlaceRef(null, 'Jug II')], $page->items[0]->places);
    }

    public function testThePageOfOsijekParsedAsAnotherCityGivesNoListingAndNamesEveryRefusedRecord(): void
    {
        $page = self::parse('osijek.json', self::osijek('1452', 'Split'));

        self::assertSame([], $page->items);
        self::assertCount(30, $page->skipped);
        self::assertStringContainsString('not in the place that was searched', $page->skipped[0]);
    }

    public function testAPageWithoutANextLinkIsTheLast(): void
    {
        $page = self::parseEdited('zagreb.json', ['links.next' => null]);

        self::assertTrue($page->last);
    }

    public function testAnEmptyRelationIsNoUserAndNoPhoto(): void
    {
        $page = self::parseEdited('zagreb.json', ['data.0.relationships.user' => [], 'data.0.relationships.mainImage' => ['data' => null]]);

        self::assertSame([false, null], [$page->items[0]->privateSeller, $page->items[0]->photoUrl]);
    }

    public function testAFieldOfAnotherTypeFailsThePageAndNamesTheField(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('App\Source\Njuskalo\AdAttributes::$title');
        self::parseEdited('zagreb.json', ['data.3.attributes.title' => null]);
    }

    /** @return iterable<string, array{RawResponse}> */
    public static function blocks(): iterable
    {
        yield 'expired token' => [new RawResponse('https://iapi.njuskalo.hr/', 401, self::JSON, '{"errors":[]}')];
        yield 'forbidden' => [new RawResponse('https://iapi.njuskalo.hr/', 403, [], '')];
        yield 'too many requests' => [new RawResponse('https://iapi.njuskalo.hr/', 429, self::JSON, '{}')];
        yield 'a redirect to the captcha' => [new RawResponse('https://iapi.njuskalo.hr/', 302, ['location' => ['https://validate.perfdrive.com/']], '')];
        yield 'an HTML page' => [new RawResponse('https://iapi.njuskalo.hr/', 200, ['content-type' => ['text/html']], '<html>Please solve the captcha</html>')];
        yield 'a captcha in JSON' => [new RawResponse('https://iapi.njuskalo.hr/', 200, self::JSON, '{"captchaUrl":"https://validate.perfdrive.com/"}')];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('blocks')]
    public function testABlockThrowsSourceBlocked(RawResponse $block): void
    {
        $this->expectException(SourceBlocked::class);
        self::adapter()->parse($block, self::zagreb());
    }

    public function testFetchPageAsksForATokenOnceThenForTheNewestListingsAsTheAppOneRequestAtATime(): void
    {
        $token = new MockResponse('{"access_token":"T0KEN","token_type":"Bearer","expires_in":21600,"scope":""}', ['response_headers' => ['Set-Cookie: __uzma=abc; path=/', 'Content-Type: application/json']]);
        $page1 = new MockResponse('{"data":[]}', ['response_headers' => ['Content-Type: application/vnd.api+json', 'Set-Cookie: __uzmb=def']]);
        $page2 = new MockResponse('{"data":[]}');
        $limiter = self::limiter(3);
        $adapter = self::adapter(new MockHttpClient([$token, $page1, $page2]), $limiter);

        $first = $adapter->fetchPage(self::zagreb(), 1);
        $second = $adapter->fetchPage(self::zagreb(), 2);

        self::assertSame(
            [['POST', 'https://iapi.njuskalo.hr/ccapi/v2/token'], ['GET', self::url(0)], ['GET', self::url(30)]],
            array_map(static fn (MockResponse $r): array => [$r->getRequestMethod(), $r->getRequestUrl()], [$token, $page1, $page2]),
        );
        self::assertSame([[self::url(0), 200, '{"data":[]}'], self::url(30)], [[$first->url, $first->status, $first->body], $second->url]);
        self::assertSame(
            ['Basic '.base64_encode('id:secret'), 'Bearer T0KEN', 'Bearer T0KEN'],
            [self::sent($token, 'authorization'), self::sent($page1, 'authorization'), self::sent($page2, 'authorization')],
        );
        self::assertSame(['__uzma=abc', '__uzma=abc; __uzmb=def'], [self::sent($page1, 'cookie'), self::sent($page2, 'cookie')]);
        self::assertSame('10005613', self::sent($page1, 'x-client-application-version'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) self::sent($page1, 'x-fingerprint'));
        self::assertSame([self::sent($token, 'x-fingerprint'), self::sent($page1, 'x-fingerprint')], [self::sent($page2, 'x-fingerprint'), self::sent($page2, 'x-fingerprint')]);
        self::assertFalse($limiter->create()->consume()->isAccepted(), 'Each of the three requests took a token of the limiter.');
    }

    public function testAFailedTokenRequestIsABlockAndKeepsNoToken(): void
    {
        $client = new MockHttpClient([
            new MockResponse('<html>blocked</html>', ['http_code' => 403, 'response_headers' => ['Content-Type: text/html']]),
            new MockResponse('{"access_token":"T0KEN","expires_in":21600}', ['response_headers' => ['Content-Type: application/json']]),
            new MockResponse('{"data":[]}'),
        ]);
        $adapter = self::adapter($client);

        try {
            $adapter->fetchPage(self::zagreb(), 1);
            self::fail('The block was not reported.');
        } catch (SourceBlocked $e) {
            self::assertSame('The token request got HTTP 403, text/html.', $e->getMessage());
        }
        $adapter->fetchPage(self::zagreb(), 1);

        self::assertSame(3, $client->getRequestsCount());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notATokenWith200')]
    public function testA200TokenResponseWithoutATokenIsABlock(string $body, string $type): void
    {
        $adapter = self::adapter(new MockHttpClient([new MockResponse($body, ['response_headers' => ['Content-Type: '.$type]])]));

        $this->expectExceptionObject(new SourceBlocked('The token request got HTTP 200, '.$type.'.'));
        $adapter->fetchPage(self::zagreb(), 1);
    }

    /** @return iterable<string, array{string, string}> */
    public static function notATokenWith200(): iterable
    {
        yield 'an HTML page' => ['<html>captcha</html>', 'text/html'];
        yield 'JSON without expires_in' => ['{"access_token":"T0KEN"}', 'application/json'];
        yield 'a number as the token' => ['{"access_token":5,"expires_in":21600}', 'application/json'];
    }

    public function testA401DropsTheTokenSoThatTheNextRunAsksForANewOne(): void
    {
        $json = ['response_headers' => ['Content-Type: application/json']];
        $client = new MockHttpClient([
            new MockResponse('{"access_token":"OLD","expires_in":21600}', $json),
            new MockResponse('{"errors":[{"status":"401"}]}', ['http_code' => 401] + $json),
            new MockResponse('{"access_token":"NEW","expires_in":21600}', $json),
            $page = new MockResponse('{"data":[]}'),
        ]);
        $adapter = self::adapter($client);

        $rejected = $adapter->fetchPage(self::zagreb(), 1);
        try {
            $adapter->parse($rejected, self::zagreb());
            self::fail('The 401 was not reported as a block.');
        } catch (SourceBlocked $e) {
            self::assertStringStartsWith('HTTP 401', $e->getMessage());
        }
        $adapter->fetchPage(self::zagreb(), 1);

        self::assertSame([4, 'Bearer NEW'], [$client->getRequestsCount(), self::sent($page, 'authorization')]);
    }

    public function testWithoutCredentialsNothingIsSent(): void
    {
        $client = new MockHttpClient();
        $adapter = new NjuskaloAdapter($client, self::getContainer()->get(StreamReaderInterface::class), new ArrayAdapter(), self::limiter(), '', '', 'app secret');

        try {
            $adapter->fetchPage(self::zagreb(), 1);
            self::fail('No error without credentials.');
        } catch (\LogicException $e) {
            self::assertSame('NJUSKALO_CLIENT_ID and NJUSKALO_CLIENT_SECRET are not set.', $e->getMessage());
        }
        self::assertSame(0, $client->getRequestsCount());
    }

    private static function adapter(HttpClientInterface $client = new MockHttpClient(), ?RateLimiterFactoryInterface $limiter = null): NjuskaloAdapter
    {
        return new NjuskaloAdapter($client, self::getContainer()->get(StreamReaderInterface::class), new ArrayAdapter(), $limiter ?? self::limiter(), 'id', 'secret', 'app secret');
    }

    /** No limit, or $tokens that come back after an hour, so that a test can count the tokens that the requests took. */
    private static function limiter(?int $tokens = null): RateLimiterFactoryInterface
    {
        return new RateLimiterFactory(['id' => 'njuskalo_request'] + (null === $tokens ? ['policy' => 'no_limit'] : ['policy' => 'token_bucket', 'limit' => $tokens, 'rate' => ['interval' => '1 hour']]), new InMemoryStorage());
    }

    private static function parse(string $fixture, SourcePlace $place): ParsedPage
    {
        return self::adapter()->parse(new RawResponse(self::url(0), 200, self::JSON, (string) file_get_contents(self::FIXTURES.$fixture)), $place);
    }

    /** @param array<string, mixed> $edits the new values by their path, such as "links.next" */
    private static function parseEdited(string $fixture, array $edits): ParsedPage
    {
        $document = json_decode((string) file_get_contents(self::FIXTURES.$fixture), true, flags: \JSON_THROW_ON_ERROR);
        foreach ($edits as $path => $value) {
            $at = &$document;
            foreach (explode('.', $path) as $key) {
                \assert(\is_array($at));
                $at = &$at[$key];
            }
            $at = $value;
            unset($at);
        }

        return self::adapter()->parse(new RawResponse(self::url(0), 200, self::JSON, json_encode($document, \JSON_THROW_ON_ERROR)), self::zagreb());
    }

    /** @param callable(ListingData): bool $has */
    private static function matching(ParsedPage $page, callable $has): int
    {
        return \count(array_filter($page->items, $has));
    }

    private static function sent(MockResponse $response, string $header): ?string
    {
        $headers = $response->getRequestOptions()['normalized_headers'] ?? [];
        \assert(\is_array($headers));
        $values = $headers[$header] ?? [];
        \assert(\is_array($values));
        $line = $values[0] ?? null;

        return \is_string($line) ? substr($line, \strlen($header) + 2) : null;
    }

    private static function url(int $offset): string
    {
        return 'https://iapi.njuskalo.hr/ccapi/v4/ad-browse?page%5Blimit%5D=30&page%5Boffset%5D='.$offset.'&filter%5BmainCategoryId%5D=10920&filter%5BlocationIds%5D=1153&sort=new&include=adListItems.image.variations%2Cbadges%2Ccategory%2CmainImage.browseVariation%2Cuser';
    }

    private static function zagreb(): SourcePlace
    {
        return new SourcePlace(Source::Njuskalo, '1153', 'Grad Zagreb', null, self::county(), watched: true);
    }

    private static function osijek(string $id, string $name): SourcePlace
    {
        $county = new Location(LocationKind::County, 'Osječko-baranjska', 'osm:r1');

        return new SourcePlace(Source::Njuskalo, $id, $name, new SourcePlace(Source::Njuskalo, '1160', 'Osječko-baranjska', null, $county), $county, watched: true);
    }

    private static function county(): Location
    {
        return new Location(LocationKind::County, 'Grad Zagreb', 'osm:r226224');
    }
}
