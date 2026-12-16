<?php

declare(strict_types=1);

namespace App\Tests\Scraper\Oglasnik;

use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Scraper\DetailData;
use App\Scraper\Exception\SourceBlockedException;
use App\Scraper\ListingData;
use App\Scraper\Oglasnik\OglasnikAdapter;
use App\Scraper\ParsedPage;
use App\Scraper\PlaceRef;
use App\Scraper\RawResponse;
use App\Scraper\Source;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\JsonStreamer\StreamReaderInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The fixtures are list pages that Oglasnik sent on 13 December 2026, with the personal data made up: every
 * description and text row (each row keeps its length), the sellers' names and phones, the streets and house numbers,
 * and the phones and e-mail addresses of the shops that the pages advertise. The tests look for the made-up name,
 * phone, street and house number of ad 4401265 in zagreb.html.
 */
final class OglasnikAdapterTest extends KernelTestCase
{
    private const string FIXTURES = __DIR__.'/../../fixtures/oglasnik/';

    public function testTheZagrebPageGivesOneHundredListingsWithTheFieldsTheSiteFills(): void
    {
        $page = self::parse('zagreb.html', self::zagreb());

        $count = static fn (callable $has): int => \count(array_filter($page->listings, $has));
        self::assertSame([], $page->skipped);
        self::assertFalse($page->isLastPage);
        self::assertSame([
            'all' => 100,
            'no place' => 1,
            'one place' => 1,
            'two places' => 98,
            'price' => 100,
            'previous price' => 0,
            'area' => 100,
            'rooms' => 100,
            'floor' => 79,
            'photo' => 100,
            'published' => 0,
            'private' => 1,
            'promoted' => 0,
        ], [
            'all' => \count($page->listings),
            'no place' => $count(static fn (ListingData $d): bool => 0 === \count($d->places)),
            'one place' => $count(static fn (ListingData $d): bool => 1 === \count($d->places)),
            'two places' => $count(static fn (ListingData $d): bool => 2 === \count($d->places)),
            'price' => $count(static fn (ListingData $d): bool => null !== $d->priceEur),
            'previous price' => $count(static fn (ListingData $d): bool => null !== $d->previousPriceEur),
            'area' => $count(static fn (ListingData $d): bool => null !== $d->areaM2),
            'rooms' => $count(static fn (ListingData $d): bool => null !== $d->rooms),
            'floor' => $count(static fn (ListingData $d): bool => null !== $d->floor),
            'photo' => $count(static fn (ListingData $d): bool => null !== $d->photoUrl),
            'published' => $count(static fn (ListingData $d): bool => null !== $d->publishedAt),
            'private' => $count(static fn (ListingData $d): bool => $d->privateSeller),
            'promoted' => $count(static fn (ListingData $d): bool => $d->promoted),
        ]);
    }

    public function testAListingIsReadWithItsUrlFromTheHtmlAndThePlacesBelowTheSearchedOne(): void
    {
        $page = self::parse('zagreb.html', self::zagreb());

        self::assertEquals(new ListingData(
            externalId: '4401265',
            url: 'https://oglasnik.hr/stanovi-najam/jednosobni-stan-malesnica-oglas-4401265',
            title: 'Jednosobni stan - Malešnica',
            places: [new PlaceRef('7662', 'Stenjevec'), new PlaceRef('7665', 'Malešnica')],
            priceEur: 500,
            previousPriceEur: null,
            areaM2: 32.0,
            rooms: 1.0,
            floor: 5.0,
            floorTo: 5.0,
            lat: null,
            lon: null,
            precision: null,
            privateSeller: true,
            photoUrl: 'https://media.oglasnik.hr/ads/0d1967d2-6a2d-4548-927a-22218aff814a-listing.jpg',
            publishedAt: null,
            bumpedAt: new \DateTimeImmutable('2026-12-13 12:19:26 UTC'),
            promoted: false,
        ), $page->listings[0]);
    }

    public function testEveryListingGetsADetailWithItsDescriptionAllPhotosAndTheAttributesOfTheSite(): void
    {
        $page = self::parse('zagreb.html', self::zagreb());

        self::assertSame(
            array_map(static fn (ListingData $d): string => $d->externalId, $page->listings),
            array_map(static fn (DetailData $d): string => $d->externalId, $page->details),
        );
        $detail = $page->details[0];
        self::assertSame('Za razgledavanje se javite porukom kroz oglas. Stan je svijetao i tih, okrenut prema jugu. Sastoji se od.', $detail->description);
        self::assertCount(11, $detail->photos);
        self::assertSame('https://media.oglasnik.hr/ads/0d1967d2-6a2d-4548-927a-22218aff814a-fullscreen.jpg', $detail->photos[0]);
        self::assertSame([
            'Vrsta stana: stan u zgradi',
            'Namještenost: namješteno',
            'Grijanje: plin etažno',
            'Tip gradnje: novogradnja',
            'Režije: posebno',
            'Dostupno od: 20.09.2026.',
            'Stanje nekretnine: odlično',
            'Godina izgradnje: 1999',
            'Energetski certifikat: ne',
            'Tip prozora: drveni',
            'Vanjska vrata: vrata drvena',
            'Tip poda: parket lamele',
            'Broj kupaonica: 1',
            'Broj sanitarnih čvorova: 1',
            'Broj parkirališnih mjesta: 20',
            'Vlasnički list: Da',
            'Građevinska dozvola: Da',
            'Uporabna dozvola: Da',
            'Kućni ljubimci dozvoljeni: ne',
            'Dodatno: lift | klima | ISDN priključak | ADSL | kablovski pristup | optički pristup | TV antena | satelitski priključak | video nadzor',
            'Blizina: autobus | bolnica | dom zdravlja | jezero, more ili rijeka | osnovna škola | park ili šuma | sportski objekti | srednja škola | trgovački centar (veliki) | vlak | vrtić',
        ], array_map(static fn (array $a): string => $a['label'].': '.implode(' | ', $a['values']), $detail->attributes));
        self::assertEquals([null, null, null, null, null, null, null, false], [$detail->rooms, $detail->floor, $detail->floorTo, $detail->lat, $detail->lon, $detail->precision, $detail->publishedAt, $detail->gone]);
    }

    public function testALongDescriptionIsReadFromTheTextRowThatTheAdRefersTo(): void
    {
        $page = self::parse('zagreb.html', self::zagreb());

        $description = (string) $page->details[2]->description;
        self::assertSame('7149254', $page->details[2]->externalId);
        self::assertSame(0x4A9, \strlen($description));
        self::assertStringStartsWith("Stan je svijetao i tih, okrenut.\nSastoji se od", $description);
        self::assertStringEndsWith('jednu mjesečnu. stan', $description);
    }

    public function testNoAttributeHoldsAColumnAPlaceholderOrThePersonalDataOfTheAd(): void
    {
        $madeUp = ['Ana Izmišljena', '+385915550101', 'Ulica Izmišljenih Ruža', '99 z'];
        $body = (string) file_get_contents(self::FIXTURES.'zagreb.html');
        foreach ($madeUp as $value) {
            self::assertStringContainsString($value, $body);
        }

        $labels = $values = [];
        foreach ([self::parse('zagreb.html', self::zagreb()), self::parse('zagreb-page-2.html', self::zagreb(), page: 2)] as $page) {
            foreach ($page->details as $detail) {
                foreach ($detail->attributes as $attribute) {
                    $labels[] = $attribute['label'];
                    $values[$attribute['label']] = [...$values[$attribute['label']] ?? [], ...$attribute['values']];
                }
            }
        }

        self::assertSame([], array_intersect(['Broj soba', 'Površina', 'Kat', 'Ulica', 'Kućni broj'], $labels));
        $all = array_merge(...array_values($values));
        self::assertSame([], array_intersect(['[object Object]', 'none', ',none', '', ...$madeUp], $all));
        self::assertSame([], array_filter($all, static fn (string $v): bool => str_starts_with($v, ',')));
        self::assertSame(['Da'], array_values(array_unique([...$values['Vlasnički list'], ...$values['Građevinska dozvola'], ...$values['Uporabna dozvola']])));
        $energy = array_unique($values['Energetski certifikat']);
        sort($energy);
        self::assertSame(['A', 'A+', 'B', 'C', 'D', 'ne'], $energy);
        self::assertSame([], array_intersect($madeUp, $labels));
    }

    public function testAPhotoUnderAPathWithNoHostIsLeftOut(): void
    {
        $body = (string) file_get_contents(self::FIXTURES.'zagreb.html');
        $body = str_replace('https://media.oglasnik.hr/ads/0d1967d2-6a2d-4548-927a-22218aff814a-fullscreen.jpg', '/v2/repository/images/_var/0/d/0d1967d2-GalleryFullscreen.jpg', $body, $count);
        self::assertSame(4, $count);

        $page = self::adapter()->parse(new RawResponse(self::url(1), 200, [], $body), self::zagreb());

        self::assertCount(100, $page->details);
        self::assertCount(10, $page->details[0]->photos);
        self::assertSame('https://media.oglasnik.hr/ads/7a56c3d1-5043-4818-b232-dd85890b4a17-fullscreen.jpg', $page->details[0]->photos[0]);
    }

    public function testAnAdWhoseTextRowIsMissingIsSkippedWithItsDetail(): void
    {
        $body = (string) file_get_contents(self::FIXTURES.'zagreb.html');
        $body = str_replace('\\n1a7:T4a9,', '\\n1ff:T4a9,', $body, $count);
        self::assertSame(1, $count);

        $page = self::adapter()->parse(new RawResponse(self::url(1), 200, [], $body), self::zagreb());

        self::assertSame([99, 99], [\count($page->listings), \count($page->details)]);
        self::assertNotContains('7149254', array_map(static fn (DetailData $d): string => $d->externalId, $page->details));
        self::assertCount(1, $page->skipped);
        self::assertStringContainsString('No text row 1a7 in the page.', $page->skipped[0]);
    }

    public function testAPremiumListingIsPromoted(): void
    {
        $body = (string) file_get_contents(self::FIXTURES.'zagreb.html');
        $body = preg_replace('/\\\\"product\\\\":\\\\"osnovni\\\\"/', '\"product\":\"premium\"', $body, 1);

        $page = self::adapter()->parse(new RawResponse(self::url(1), 200, [], (string) $body), self::zagreb());

        self::assertSame([true, false], [$page->listings[0]->promoted, $page->listings[1]->promoted]);
    }

    public function testAnAdWithAFieldOfAnotherTypeIsSkippedAndTheFieldIsNamed(): void
    {
        $body = (string) file_get_contents(self::FIXTURES.'zagreb.html');
        $body = preg_replace('/\\\\"id\\\\":7662,/', '\\"id\\":null,', $body, 1, $count);
        self::assertSame(1, $count);

        $page = self::adapter()->parse(new RawResponse(self::url(1), 200, [], (string) $body), self::zagreb());

        self::assertCount(99, $page->listings);
        self::assertNotContains('4401265', array_map(static fn (ListingData $d): string => $d->externalId, $page->listings));
        self::assertCount(1, $page->skipped);
        self::assertStringContainsString('App\Scraper\Oglasnik\Json\Location::$id', $page->skipped[0]);
    }

    public function testAPageIsTheLastWhenItsNumberFromTheUrlReachesTheTotal(): void
    {
        // Zagreb had 1069 listings, so page 11 is the last.
        $second = self::parse('zagreb-page-2.html', self::zagreb(), page: 2);
        $eleventh = self::parse('zagreb-page-2.html', self::zagreb(), page: 11);

        self::assertCount(100, $second->listings);
        self::assertSame([], $second->skipped);
        self::assertSame([false, true], [$second->isLastPage, $eleventh->isLastPage]);
    }

    public function testTheLastPageOfAPlaceIsMarkedLast(): void
    {
        $osijek = new SourcePlace(Source::Oglasnik, '4122', 'Osijek', new SourcePlace(Source::Oglasnik, '3920', 'Osječko-baranjska', null, self::county()), self::county(), watched: true);

        $page = self::parse('osijek.html', $osijek);

        self::assertCount(54, $page->listings);
        self::assertTrue($page->isLastPage);
    }

    public function testThePageOfOsijekParsedAsZagrebGivesNoListingAndNamesEveryRefusedRecord(): void
    {
        $page = self::parse('osijek.html', self::zagreb());

        self::assertSame([], $page->listings);
        self::assertCount(54, $page->skipped);
        self::assertStringContainsString('not in the place that was searched', $page->skipped[0]);
    }

    public function testABlockPageThrowsSourceBlockedException(): void
    {
        $block = new RawResponse(self::url(1), 403, ['server' => ['cloudflare']], '<!DOCTYPE html><title>Just a moment...</title>');

        $this->expectException(SourceBlockedException::class);
        $this->expectExceptionMessage('HTTP 403');
        self::adapter()->parse($block, self::zagreb());
    }

    public function testFetchPageAsksForTheNewestListingsOfThePlaceAsFirefoxAndKeepsTheResponseAsItCame(): void
    {
        $mock = new MockResponse('<html>moved</html>', ['http_code' => 301, 'response_headers' => ['Location: https://oglasnik.hr/elsewhere']]);
        $client = new MockHttpClient($mock);

        $response = self::adapter($client)->fetchPage(self::zagreb(), 2);

        self::assertSame(['GET', self::url(2)], [$mock->getRequestMethod(), $mock->getRequestUrl()]);
        $headers = (array) $mock->getRequestOptions()['headers'];
        self::assertContains('User-Agent: Mozilla/5.0 (X11; Linux x86_64; rv:153.0) Gecko/20100101 Firefox/153.0', $headers);
        self::assertContains('Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', $headers, 'What Firefox 132 and later sends when it opens a page.');
        self::assertContains('Accept-Language: hr-HR,hr;q=0.8,en-US;q=0.5,en;q=0.3', $headers);
        self::assertSame(0, $mock->getRequestOptions()['max_redirects']);
        self::assertSame([self::url(2), 301, ['https://oglasnik.hr/elsewhere'], '<html>moved</html>'], [$response->url, $response->status, $response->headers['location'], $response->body]);
    }

    public function testPageOneIsAskedForWithoutAPageNumber(): void
    {
        $client = new MockHttpClient(static fn (string $method, string $url): MockResponse => new MockResponse($url));

        $response = self::adapter($client)->fetchPage(self::zagreb(), 1);

        self::assertSame('https://oglasnik.hr/stanovi-najam?f%5B4%5D%5B7442%5D=true&sort=newest', $response->body);
    }

    private static function adapter(HttpClientInterface $client = new MockHttpClient()): OglasnikAdapter
    {
        return new OglasnikAdapter($client, self::getContainer()->get(StreamReaderInterface::class));
    }

    private static function parse(string $fixture, SourcePlace $place, int $page = 1): ParsedPage
    {
        $body = (string) file_get_contents(self::FIXTURES.$fixture);

        return self::adapter()->parse(new RawResponse(self::url($page), 200, [], $body), $place);
    }

    private static function url(int $page): string
    {
        return 'https://oglasnik.hr/stanovi-najam?f%5B4%5D%5B7442%5D=true&sort=newest'.($page > 1 ? '&page='.$page : '');
    }

    private static function zagreb(): SourcePlace
    {
        return new SourcePlace(Source::Oglasnik, '7442', 'Grad Zagreb', null, self::county(), watched: true);
    }

    private static function county(): Location
    {
        return new Location(LocationKind::County, 'Grad Zagreb', 'osm:r1006');
    }
}
