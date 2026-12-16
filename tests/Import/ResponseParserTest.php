<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Archive\ResponseArchive;
use App\Archive\UnreadableBodyException;
use App\Entity\FetchResponse;
use App\Entity\FetchRun;
use App\Entity\Listing;
use App\Import\ListingStore;
use App\Import\ParseFailure;
use App\Import\ResponseParser;
use App\Scraper\Exception\SourceBlockedException;
use App\Scraper\ParsedPage;
use App\Scraper\RawResponse;
use App\Scraper\Source;
use App\Tests\Factory\FetchRunFactory;
use App\Tests\Factory\SourcePlaceFactory;
use App\Tests\Scraper\JsonAdapter;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @phpstan-import-type JsonAd from JsonAdapter
 * @phpstan-import-type JsonDetail from JsonAdapter
 */
final class ResponseParserTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private ResponseArchive $archive;
    private JsonAdapter $site;
    private ResponseParser $parser;
    private string $dir;
    private FetchRun $run;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->connection = $this->em->getConnection();
        $this->archive = $container->get(ResponseArchive::class);
        $this->dir = $container->getParameter('app.archive.dir');
        new Filesystem()->remove($this->dir);

        $place = SourcePlaceFactory::new(['source' => Source::Njuskalo, 'name' => 'Grad Zagreb']);
        $this->run = FetchRunFactory::createOne(['place' => $place]);

        $this->site = new JsonAdapter();
        $this->parser = new ResponseParser($container->get(EntityManagerInterface::class), $this->archive, $container->get(ListingStore::class), new ServiceLocator([Source::Njuskalo->value => fn (): JsonAdapter => $this->site]));
    }

    public function testANewListingIsSeenAtTheTimeOfItsResponseNotOfTheParsing(): void
    {
        $response = $this->respond('15:00', [['id' => 'A', 'price' => 900]]);

        $this->parse($response);

        self::assertSame(
            ['first_seen_at' => '2026-12-13 15:00:00', 'last_seen_at' => '2026-12-13 15:00:00', 'price_eur' => 900, 'previous_price_eur' => null, 'price_changed_at' => null],
            $this->listing('A', 'first_seen_at, last_seen_at, price_eur, previous_price_eur, price_changed_at'),
        );
        self::assertSame(['2026-12-13 18:00:00', null], $this->connection->fetchNumeric('SELECT parsed_at, parse_error FROM fetch_response'));
    }

    public function testARenewalIsTheSameListing(): void
    {
        $this->parse(
            $this->respond('15:00', [['id' => 'A', 'price' => 900, 'bumped' => '2026-12-13 12:00 UTC', 'title' => 'Stan']]),
            $this->respond('16:05', [['id' => 'A', 'price' => 900, 'bumped' => '2026-12-13 16:00 UTC', 'title' => 'Stan, obnovljen']]),
        );

        self::assertSame(1, $this->connection->fetchOne('SELECT COUNT(*) FROM listing'));
        self::assertSame(
            ['title' => 'Stan, obnovljen', 'bumped_at' => '2026-12-13 16:00:00', 'first_seen_at' => '2026-12-13 15:00:00', 'last_seen_at' => '2026-12-13 16:05:00', 'previous_price_eur' => null, 'price_changed_at' => null],
            $this->listing('A', 'title, bumped_at, first_seen_at, last_seen_at, previous_price_eur, price_changed_at'),
        );
        self::assertSame([900], $this->prices('A'));
    }

    public function testAPriceChangeIsDatedAtTheResponseThatHadItFirst(): void
    {
        $this->parse(
            $this->respond('15:00', [['id' => 'A', 'price' => 900]]),
            $this->respond('16:00', [['id' => 'A', 'price' => 850]]),
            $this->respond('17:00', [['id' => 'A', 'price' => 850]]),
        );

        self::assertSame(['price_eur' => 850, 'previous_price_eur' => 900, 'price_changed_at' => '2026-12-13 16:00:00'], $this->listing('A', 'price_eur, previous_price_eur, price_changed_at'));
        self::assertSame([900, 850], $this->prices('A'));
        self::assertTrue($this->entity('A')->priceDropped());
    }

    /** @return iterable<string, array{list<int>}> */
    public static function orders(): iterable
    {
        yield 'in the order fetched' => [[0, 1, 2]];
        yield 'the last before the middle' => [[0, 2, 1]];
        yield 'backwards' => [[2, 1, 0]];
    }

    /** @param list<int> $order */
    #[DataProvider('orders')]
    public function testThePricePairIsTheSameInWhateverOrderTheResponsesAreParsed(array $order): void
    {
        $responses = [
            $this->respond('15:00:00', [['id' => 'A', 'price' => 900]]),
            $this->respond('15:00:01', [['id' => 'A', 'price' => 800]]),
            $this->respond('15:00:02', [['id' => 'A', 'price' => 850]]),
        ];

        $this->parse(...array_map(static fn (int $i): int => $responses[$i], $order));
        $once = [$this->listing('A', 'price_eur, previous_price_eur, price_changed_at'), $this->prices('A')];
        $this->parse(...$responses);

        self::assertSame([['price_eur' => 850, 'previous_price_eur' => 800, 'price_changed_at' => '2026-12-13 15:00:02'], [900, 800, 850]], $once);
        self::assertSame($once, [$this->listing('A', 'price_eur, previous_price_eur, price_changed_at'), $this->prices('A')], 'Parsing all three again changes nothing.');
        self::assertFalse($this->entity('A')->priceDropped(), '850 after 800 is a rise.');
    }

    public function testAHiddenPriceIsNoPrice(): void
    {
        $this->parse(
            $this->respond('15:00:00', [['id' => 'A', 'price' => 900]]),
            $this->respond('15:00:01', [['id' => 'A', 'price' => 800]]),
            $this->respond('15:00:02', [['id' => 'A', 'price' => null]]),
            $this->respond('15:00:03', [['id' => 'A', 'price' => 850]]),
        );

        self::assertSame(['price_eur' => 850, 'previous_price_eur' => 800], $this->listing('A', 'price_eur, previous_price_eur'), 'The price before 850 is 800, not the 900 from before the gap.');
        self::assertSame([900, 800, 850], $this->prices('A'));
        self::assertFalse($this->entity('A')->priceDropped());
    }

    public function testTheEarlierPriceThatTheSiteReportsHasNoTimeOfChange(): void
    {
        $this->parse($this->respond('15:00', [['id' => 'A', 'price' => 900, 'previous' => 1000]]));

        self::assertSame(['price_eur' => 900, 'previous_price_eur' => 1000, 'price_changed_at' => null], $this->listing('A', 'price_eur, previous_price_eur, price_changed_at'));
        self::assertSame([1000, 900], $this->prices('A'));
    }

    public function testTheEarlierPriceThatTheSiteReportsStaysBeforeEveryPriceWeSaw(): void
    {
        $this->parse(
            $this->respond('15:00', [['id' => 'A', 'price' => 900, 'previous' => 1000]]),
            $this->respond('16:00', [['id' => 'A', 'price' => 800]]),
            $this->respond('17:00', [['id' => 'A', 'price' => 1000]]),
            $this->respond('18:00', [['id' => 'A', 'price' => 950]]),
        );

        self::assertSame(['price_eur' => 950, 'previous_price_eur' => 1000, 'price_changed_at' => '2026-12-13 18:00:00'], $this->listing('A', 'price_eur, previous_price_eur, price_changed_at'));
        self::assertSame([1000, 900, 800, 1000, 950], $this->prices('A'));
    }

    public function testAPriceThatCameBackIsTheCurrentPriceAlsoWhenTheResponseBetweenIsParsedLast(): void
    {
        $first = $this->respond('15:00:00', [['id' => 'A', 'price' => 900]]);
        $between = $this->respond('15:00:01', [['id' => 'A', 'price' => 800]]);
        $last = $this->respond('15:00:02', [['id' => 'A', 'price' => 900]]);

        $this->parse($first, $last, $between);

        self::assertSame(['price_eur' => 900, 'previous_price_eur' => 800, 'price_changed_at' => '2026-12-13 15:00:02'], $this->listing('A', 'price_eur, previous_price_eur, price_changed_at'));
        self::assertSame([900, 800, 900], $this->prices('A'));
    }

    public function testALateResponseMovesFirstSeenBackAndNothingElse(): void
    {
        $morning = $this->respond('08:00', [['id' => 'Y', 'price' => 900]]);
        $late = $this->respond('11:00', [['id' => 'X', 'price' => 700, 'bumped' => '2026-12-13 10:50 UTC'], ['id' => 'Y', 'price' => 900]]);
        $noon = $this->respond('12:00', [['id' => 'X', 'price' => 700, 'bumped' => '2026-12-13 10:50 UTC'], ['id' => 'Y', 'price' => 850, 'bumped' => '2026-12-13 11:55 UTC']]);
        $this->parse($morning, $noon);
        $columns = 'id, place_id, last_seen_at, last_response_id, title, price_eur, previous_price_eur, price_changed_at, bumped_at, floor';
        $before = $this->dump($columns);

        $this->parse($late);

        self::assertSame(['first_seen_at' => '2026-12-13 11:00:00', 'last_seen_at' => '2026-12-13 12:00:00'], $this->listing('X', 'first_seen_at, last_seen_at'));
        self::assertSame($before, $this->dump($columns), 'No state, no last_seen_at, no price change.');
        self::assertSame(['2026-12-13 11:00:00'], $this->connection->fetchFirstColumn("SELECT p.seen_at FROM price_point p JOIN listing l ON l.id = p.listing_id WHERE l.external_id = 'X'"), 'The price of X was first seen at 11:00.');
        self::assertSame([900, 850], $this->prices('Y'));
    }

    public function testTwoResponsesOfOneSecondAreStillOneBeforeTheOther(): void
    {
        $first = $this->respond('15:00:00.1', [['id' => 'A', 'price' => 900]]);
        $second = $this->respond('15:00:00.2', [['id' => 'A', 'price' => 800]]);

        $this->parse($first, $second, $first);

        self::assertSame(['price_eur' => 800, 'previous_price_eur' => 900, 'last_response_id' => $second], $this->listing('A', 'price_eur, previous_price_eur, last_response_id'));
        self::assertTrue($this->entity('A')->priceDropped());
    }

    public function testAResponseThatTheParserFailedOnIsParsedAgainAfterTheFix(): void
    {
        $this->parse($this->respond('08:00', [['id' => 'Y', 'price' => 900]]));
        $before = $this->dump();
        $this->site->broken = new \UnexpectedValueException('Undefined array key "attributes"');
        $response = $this->respond('10:00', [['id' => 'X', 'price' => 700, 'bumped' => '2026-12-13 09:50 UTC'], ['id' => 'Y', 'price' => 850, 'bumped' => '2026-12-13 09:55 UTC']]);

        self::assertInstanceOf(ParseFailure::class, $this->parser->parse($this->response($response), new \DateTimeImmutable('2026-12-13 10:00:05 UTC')));
        $error = $this->connection->fetchOne('SELECT parse_error FROM fetch_response WHERE id = ?', [$response]);
        self::assertIsString($error);
        self::assertStringContainsString('Undefined array key "attributes"', $error);
        self::assertSame($before, $this->dump(), 'The listings are untouched.');

        $this->site->broken = null;
        $this->parse($response);

        self::assertSame(['first_seen_at' => '2026-12-13 10:00:00', 'last_seen_at' => '2026-12-13 10:00:00'], $this->listing('X', 'first_seen_at, last_seen_at'));
        self::assertSame(['price_eur' => 850, 'previous_price_eur' => 900, 'price_changed_at' => '2026-12-13 10:00:00'], $this->listing('Y', 'price_eur, previous_price_eur, price_changed_at'));
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM fetch_response WHERE parse_error IS NOT NULL'));
    }

    public function testAResponseParsedAgainWithAnotherPriceSaysOnlyTheNewOne(): void
    {
        $this->site->misreadPrices = 100;
        $response = $this->respond('15:00', [['id' => 'A', 'price' => 900]]);
        $this->parse($response);

        $this->site->misreadPrices = 0;
        $this->parse($response);

        self::assertSame(['price_eur' => 900, 'previous_price_eur' => null, 'price_changed_at' => null], $this->listing('A', 'price_eur, previous_price_eur, price_changed_at'));
        self::assertSame([900], $this->prices('A'));
    }

    public function testParsingEveryResponseAgainInAnyOrderChangesNothing(): void
    {
        $trnje = [['33', 'Trnje']];
        $responses = [
            $this->respond('08:00', [['id' => 'A', 'price' => 900, 'places' => $trnje], ['id' => 'B', 'price' => 500]]),
            $this->respond('09:00', [['id' => 'A', 'price' => 900, 'bumped' => '2026-12-13 08:55 UTC', 'places' => $trnje], ['id' => 'B', 'price' => 450]]),
            $this->respond('10:00', [['id' => 'C', 'price' => 600, 'places' => [['33', 'Trnje'], ['34', 'Martinovka']]], ['id' => 'A', 'price' => 950, 'places' => $trnje]]),
        ];
        $this->parse(...$responses);
        $before = [$this->dump(), $this->dump('*', 'price_point'), $this->dump('*', 'source_place')];

        $this->parse(...$responses);
        self::assertSame($before, [$this->dump(), $this->dump('*', 'price_point'), $this->dump('*', 'source_place')], 'In the order they were fetched.');
        $this->parse(...array_reverse($responses));
        self::assertSame($before, [$this->dump(), $this->dump('*', 'price_point'), $this->dump('*', 'source_place')], 'Backwards.');

        $this->forgetColumnsAddedLater();
        $this->parse(...$responses);
        self::assertSame($before[0], $this->dump());
    }

    public function testAPlaceWithoutAnIdIsFoundByItsNameUnderItsParent(): void
    {
        $vrbani = [[null, 'Trešnjevka - jug'], [null, 'Vrbani']];
        $this->parse(
            $this->respond('08:00', [
                ['id' => 'A', 'price' => 900, 'places' => $vrbani],
                ['id' => 'B', 'price' => 800, 'places' => [[null, 'Trnje'], [null, 'Vrbani']]],
                ['id' => 'C', 'price' => 700, 'places' => $vrbani],
            ]),
            $this->respond('09:00', [['id' => 'D', 'price' => 600, 'places' => $vrbani]]),
        );

        self::assertSame(
            [[1, 'Grad Zagreb', null], [2, 'Trešnjevka - jug', 1], [3, 'Vrbani', 2], [4, 'Trnje', 1], [5, 'Vrbani', 4]],
            $this->connection->fetchAllNumeric('SELECT id, name, parent_id FROM source_place ORDER BY id'),
        );
        self::assertSame([['A', 3], ['B', 5], ['C', 3], ['D', 3]], $this->connection->fetchAllNumeric('SELECT external_id, place_id FROM listing ORDER BY external_id'));
    }

    public function testABlockIsRecordedOnTheResponseAndThrown(): void
    {
        $this->site->broken = new SourceBlockedException('captcha');
        $response = $this->respond('15:00', [['id' => 'A', 'price' => 900]]);

        try {
            $this->parse($response);
            self::fail('A block is thrown.');
        } catch (SourceBlockedException) {
        }

        self::assertSame(SourceBlockedException::class.': captcha', $this->connection->fetchOne('SELECT parse_error FROM fetch_response'));
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM listing'));
    }

    public function testABodyThatCannotBeReadIsNoFaultOfTheParser(): void
    {
        $response = $this->respond('15:00', [['id' => 'A', 'price' => 900]]);
        $sha = $this->connection->fetchOne('SELECT body_sha256 FROM fetch_response');
        \assert(\is_string($sha));
        new Filesystem()->dumpFile($this->dir.'/njuskalo/2026-12-13/'.$sha.'.gz', 'damaged');

        try {
            $this->parse($response);
            self::fail('A damaged body stops the parse.');
        } catch (UnreadableBodyException) {
        }

        self::assertSame([null, null], $this->connection->fetchNumeric('SELECT parsed_at, parse_error FROM fetch_response'), 'The response waits, unparsed and without an error.');
    }

    public function testAListingKeepsTheFirstResponseThatHadItInWhateverOrderTheyAreParsed(): void
    {
        $morning = $this->respond('08:00', [['id' => 'A', 'price' => 900]]);
        $noon = $this->respond('12:00', [['id' => 'A', 'price' => 900], ['id' => 'B', 'price' => 800]]);

        $this->parse($noon, $morning, $noon);

        self::assertSame([['A', $morning], ['B', $noon]], $this->connection->fetchAllNumeric('SELECT external_id, first_response_id FROM listing ORDER BY external_id'));
    }

    public function testAListingFromBeforeTheFirstResponseColumnNeverGetsOne(): void
    {
        $morning = $this->respond('08:00', [['id' => 'A', 'price' => 900]]);
        $noon = $this->respond('12:00', [['id' => 'A', 'price' => 900]]);
        $this->parse($noon);
        $this->connection->executeStatement('UPDATE listing SET first_response_id = NULL');
        $this->em->clear();

        $this->parse($morning, $noon);

        self::assertNull($this->listing('A', 'first_response_id')['first_response_id']);
    }

    public function testAPageCreatesItsListingsAndTheDetailsItCarries(): void
    {
        $response = $this->respond('15:00', [['id' => 'A', 'price' => 900], ['id' => 'B', 'price' => 800]], [
            ['id' => 'B', 'description' => "Stan B.\nBez ljubimaca.", 'photos' => ['https://example.invalid/b1.jpg', 'https://example.invalid/b2.jpg'], 'attributes' => [['label' => 'Grijanje', 'values' => ['Plin', 'Klima']]], 'rooms' => 2.5],
        ]);

        $this->parse($response);

        self::assertSame([[
            'external_id' => 'B',
            'response_id' => $response,
            'description' => "Stan B.\nBez ljubimaca.",
            'photos' => ['https://example.invalid/b1.jpg', 'https://example.invalid/b2.jpg'],
            'attributes' => [['label' => 'Grijanje', 'values' => ['Plin', 'Klima']]],
            'rooms' => 2.5,
            'gone' => 0,
        ]], $this->details());
        self::assertSame(['2026-12-13 18:00:00', null], $this->connection->fetchNumeric('SELECT parsed_at, parse_error FROM fetch_response'));
    }

    public function testADetailWithoutItsListingInTheResponseFindsTheListingOfAnEarlierResponse(): void
    {
        $list = $this->respond('15:00', [['id' => 'A', 'price' => 900]]);
        $detail = $this->respond('15:10', [], [['id' => 'A', 'description' => 'Stan A']]);

        $this->parse($list, $detail);

        self::assertSame([['A', $detail, 'Stan A']], array_map(static fn (array $row): array => [$row['external_id'], $row['response_id'], $row['description']], $this->details()));
        self::assertSame(['last_seen_at' => '2026-12-13 15:00:00', 'last_response_id' => $list], $this->listing('A', 'last_seen_at, last_response_id'), 'A detail is no sighting of the listing.');
    }

    public function testADetailParsedTwiceIsWrittenOnce(): void
    {
        $list = $this->respond('15:00', [['id' => 'A', 'price' => 900]]);
        $detail = $this->respond('15:10', [], [['id' => 'A', 'description' => 'Stan A', 'rooms' => 1.0]]);
        $this->parse($list, $detail);
        $once = $this->details();

        $this->parse($detail, $list, $detail);

        self::assertCount(1, $once);
        self::assertSame($once, $this->details());
    }

    /** @return iterable<string, array{bool}> */
    public static function detailOrders(): iterable
    {
        yield 'in the order fetched' => [false];
        yield 'the later first' => [true];
    }

    #[DataProvider('detailOrders')]
    public function testTheLaterDetailReplacesEveryColumnInWhateverOrderTheyAreParsed(bool $laterFirst): void
    {
        $list = $this->respond('15:00', [['id' => 'A', 'price' => 900]]);
        $earlier = $this->respond('15:10', [], [['id' => 'A', 'description' => 'Stari opis', 'photos' => ['https://example.invalid/a.jpg'], 'rooms' => 1.0]]);
        $later = $this->respond('15:20', [], [['id' => 'A', 'description' => 'Novi opis']]);

        $this->parse($list, ...($laterFirst ? [$later, $earlier] : [$earlier, $later]));

        self::assertSame([[
            'external_id' => 'A',
            'response_id' => $later,
            'description' => 'Novi opis',
            'photos' => [],
            'attributes' => [],
            'rooms' => null,
            'gone' => 0,
        ]], $this->details());
    }

    public function testADetailWhoseListingIsUnknownIsALineInTheParseErrorAndNoRow(): void
    {
        $response = $this->respond('15:00', [['id' => 'A', 'price' => 900]], [['id' => 'A', 'description' => 'Stan A'], ['id' => 'Z', 'description' => 'Stan Z']]);

        $page = $this->parser->parse($this->response($response), new \DateTimeImmutable('2026-12-13 18:00 UTC'));

        self::assertInstanceOf(ParsedPage::class, $page);
        self::assertSame(['detail Z: no listing has this id'], $page->skipped);
        self::assertSame('detail Z: no listing has this id', $this->connection->fetchOne('SELECT parse_error FROM fetch_response'));
        self::assertSame(['A'], array_column($this->details(), 'external_id'));
    }

    private function forgetColumnsAddedLater(): void
    {
        $this->connection->executeStatement("UPDATE listing SET floor = NULL, floor_to = NULL, title = ''");
        $this->em->clear();
    }

    /**
     * @param list<JsonAd>     $ads
     * @param list<JsonDetail> $details
     */
    private function respond(string $time, array $ads, array $details = []): int
    {
        return $this->archive->store($this->run, new RawResponse('https://example.invalid/', 200, [], JsonAdapter::body($ads, $details)), new \DateTimeImmutable("2026-12-13 $time UTC"))->id ?? throw new \LogicException();
    }

    private function parse(int ...$responses): void
    {
        foreach ($responses as $response) {
            $this->parser->parse($this->response($response), new \DateTimeImmutable('2026-12-13 18:00 UTC'));
        }
    }

    /** By its id, because a test may have cleared the manager. */
    private function response(int $id): FetchResponse
    {
        return $this->em->find(FetchResponse::class, $id) ?? throw new \LogicException("No response $id.");
    }

    /** @return array<string, mixed> */
    private function listing(string $id, string $columns): array
    {
        return $this->connection->fetchAssociative("SELECT $columns FROM listing WHERE external_id = ?", [$id]) ?: throw new \LogicException("No listing $id.");
    }

    /** @return list<mixed> in the order of their responses */
    private function prices(string $id): array
    {
        return $this->connection->fetchFirstColumn('SELECT p.price_eur FROM price_point p JOIN listing l ON l.id = p.listing_id WHERE l.external_id = ? ORDER BY p.seen_at, p.response_id', [$id]);
    }

    private function entity(string $id): Listing
    {
        $this->em->clear();

        return $this->em->getRepository(Listing::class)->findOneBy(['externalId' => $id]) ?? throw new \LogicException("No listing $id.");
    }

    /** @return list<array<string, mixed>> the detail rows, with their JSON decoded */
    private function details(): array
    {
        /** @var list<array{external_id: string, response_id: int, description: ?string, photos: string, attributes: string, rooms: ?float, gone: int}> $rows */
        $rows = $this->connection->fetchAllAssociative('SELECT l.external_id, d.response_id, d.description, d.photos, d.attributes, d.rooms, d.gone FROM listing_detail d JOIN listing l ON l.id = d.listing_id ORDER BY l.external_id');

        return array_map(static fn (array $row): array => array_replace($row, ['photos' => json_decode($row['photos'], true), 'attributes' => json_decode($row['attributes'], true)]), $rows);
    }

    private function dump(string $columns = '*', string $table = 'listing'): string
    {
        return json_encode($this->connection->fetchAllAssociative("SELECT $columns FROM $table ORDER BY id"), \JSON_THROW_ON_ERROR);
    }
}
