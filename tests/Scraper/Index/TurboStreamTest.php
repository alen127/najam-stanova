<?php

declare(strict_types=1);

namespace App\Tests\Scraper\Index;

use App\Scraper\Index\TurboStream;
use PHPUnit\Framework\TestCase;

final class TurboStreamTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../../fixtures/index/';

    /**
     * The fixture is what encode() of the npm package turbo-stream 2.4.1 wrote for this input:
     *
     *     {
     *       date: new Date(Date.UTC(2026, 11, 13, 20, 0, 11, 248)),
     *       map: new Map([["a", 1], ["b", [1, 2]]]),
     *       set: new Set(["x", "y"]),
     *       shared: "same",
     *       again: "same",
     *       hole: [1, , 3],
     *       specials: [null, undefined, -0, Infinity],
     *       later: Promise.resolve({ ads: [{ code: 7324870, price: 1000 }] }),
     *       failed: Promise.reject(new TypeError("gone")),
     *       url: new URL("https://www.index.hr/oglasi"),
     *     }
     */
    public function testItDecodesWhatTurboStreamEncodesWithThePromisesOfTheLaterLines(): void
    {
        $decoded = TurboStream::decode((string) file_get_contents(self::FIXTURES.'turbo-stream-sample.data'));

        self::assertSame([
            'date' => '2026-12-13T20:00:11.248Z',
            'map' => ['a' => 1, 'b' => [1, 2]],
            'set' => ['x', 'y'],
            'shared' => 'same',
            'again' => 'same',
            'hole' => [1, null, 3],
            'specials' => [null, null, -0.0, \INF],
            'later' => ['ads' => [['code' => 7324870, 'price' => 1000]]],
            'failed' => ['__error' => 'gone', 'type' => 'TypeError'],
            'url' => 'https://www.index.hr/oglasi',
        ], $decoded);
    }

    public function testARedirectIsTheValueOfReactRoutersPlugin(): void
    {
        $decoded = TurboStream::decode((string) file_get_contents(self::FIXTURES.'zagreb-redirect.data'));

        self::assertSame(['__plugin' => 'SingleFetchRedirect', 'args' => [[
            'redirect' => '/nekretnine/najam-stanova/grad-zagreb/pretraga?searchQuery=%7B%22category%22%3A%22najam-stanova%22%2C%22module%22%3A%22nekretnine%22%2C%22includeCountyIds%22%3A%5B%22056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb%22%5D%2C%22sortOption%22%3A4%7D',
            'status' => 302,
            'revalidate' => false,
            'reload' => false,
            'replace' => false,
        ]]], $decoded);
    }

    public function testAPageOfIndexHasItsAds(): void
    {
        /** @var array{'routes/seo-page': array{data: array{data: array{listing: array{page: int, nextPage: ?int, count: int, ads: list<array<string, mixed>>}}}}} $decoded */
        $decoded = TurboStream::decode((string) file_get_contents(self::FIXTURES.'zagreb-page-2.data'));

        $listing = $decoded['routes/seo-page']['data']['data']['listing'];
        self::assertSame([2, 3, 2909, 24], [$listing['page'], $listing['nextPage'], $listing['count'], \count($listing['ads'])]);
        self::assertSame(7324870, $listing['ads'][5]['code']);
        self::assertSame(['area' => 69.66, 'yearBuilt' => '2000-01-01T00:00:00Z', 'numberOfRooms' => 3], $listing['ads'][5]['summary']);
    }

    public function testAnHtmlPageIsNotATurboStream(): void
    {
        $this->expectException(\JsonException::class);
        TurboStream::decode('<!DOCTYPE html><title>Just a moment...</title>');
    }
}
