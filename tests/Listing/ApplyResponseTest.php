<?php

declare(strict_types=1);

namespace App\Tests\Listing;

use App\Doctrine\Managers;
use App\Entity\FetchRun;
use App\Entity\Listing;
use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Source\ApplyResponse;
use App\Source\ArchiveUnreadable;
use App\Source\FetchMode;
use App\Source\ListingStore;
use App\Source\ParserFailed;
use App\Source\RawResponse;
use App\Source\ResponseArchive;
use App\Source\Source;
use App\Source\SourceBlocked;
use App\Tests\Doctrine\TestSchema;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;

final class ApplyResponseTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private ResponseArchive $archive;
    private JsonAdapter $site;
    private ApplyResponse $apply;
    private string $dir;
    private int $runId;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->connection = $this->em->getConnection();
        $this->archive = $container->get(ResponseArchive::class);
        $this->dir = $container->getParameter('app.archive.dir');
        new Filesystem()->remove($this->dir);

        TestSchema::recreate($this->em);
        $zagreb = new Location(LocationKind::County, 'Grad Zagreb', 'osm:r226224');
        $place = new SourcePlace(Source::Njuskalo, '1153', 'Grad Zagreb', null, $zagreb, watched: true);
        $run = new FetchRun($place, FetchMode::Newest, 1, new \DateTimeImmutable('2026-12-13 07:59 UTC'));
        array_map($this->em->persist(...), [$zagreb, $place, $run]);
        $this->em->flush();
        $this->runId = $run->id ?? throw new \LogicException();

        $this->site = new JsonAdapter();
        $this->apply = new ApplyResponse($container->get(Managers::class), $this->archive, new ListingStore(), new ServiceLocator([Source::Njuskalo->value => fn (): JsonAdapter => $this->site]));
    }

    public function testANewListingIsSeenAtTheTimeOfItsResponseNotOfTheParsing(): void
    {
        $response = $this->respond('15:00', [['id' => 'A', 'price' => 900]]);

        $this->apply($response);

        self::assertSame(
            ['first_seen_at' => '2026-12-13 15:00:00', 'last_seen_at' => '2026-12-13 15:00:00', 'price_eur' => 900, 'previous_price_eur' => null, 'price_changed_at' => null],
            $this->listing('A', 'first_seen_at, last_seen_at, price_eur, previous_price_eur, price_changed_at'),
        );
        self::assertSame(['2026-12-13 18:00:00', null], $this->connection->fetchNumeric('SELECT parsed_at, parse_error FROM fetch_response'));
    }

    public function testARenewalIsTheSameListing(): void
    {
        $this->apply(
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
        $this->apply(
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

        $this->apply(...array_map(static fn (int $i): int => $responses[$i], $order));
        $once = [$this->listing('A', 'price_eur, previous_price_eur, price_changed_at'), $this->prices('A')];
        $this->apply(...$responses);

        self::assertSame([['price_eur' => 850, 'previous_price_eur' => 800, 'price_changed_at' => '2026-12-13 15:00:02'], [900, 800, 850]], $once);
        self::assertSame($once, [$this->listing('A', 'price_eur, previous_price_eur, price_changed_at'), $this->prices('A')], 'Parsing all three again changes nothing.');
        self::assertFalse($this->entity('A')->priceDropped(), '850 after 800 is a rise.');
    }

    public function testAHiddenPriceIsNoPrice(): void
    {
        $this->apply(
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
        $this->apply($this->respond('15:00', [['id' => 'A', 'price' => 900, 'previous' => 1000]]));

        self::assertSame(['price_eur' => 900, 'previous_price_eur' => 1000, 'price_changed_at' => null], $this->listing('A', 'price_eur, previous_price_eur, price_changed_at'));
        self::assertSame([1000, 900], $this->prices('A'));
    }

    public function testTheEarlierPriceThatTheSiteReportsStaysBeforeEveryPriceWeSaw(): void
    {
        $this->apply(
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

        $this->apply($first, $last, $between);

        self::assertSame(['price_eur' => 900, 'previous_price_eur' => 800, 'price_changed_at' => '2026-12-13 15:00:02'], $this->listing('A', 'price_eur, previous_price_eur, price_changed_at'));
        self::assertSame([900, 800, 900], $this->prices('A'));
    }

    public function testALateResponseMovesFirstSeenBackAndNothingElse(): void
    {
        $morning = $this->respond('08:00', [['id' => 'Y', 'price' => 900]]);
        $late = $this->respond('11:00', [['id' => 'X', 'price' => 700, 'bumped' => '2026-12-13 10:50 UTC'], ['id' => 'Y', 'price' => 900]]);
        $noon = $this->respond('12:00', [['id' => 'X', 'price' => 700, 'bumped' => '2026-12-13 10:50 UTC'], ['id' => 'Y', 'price' => 850, 'bumped' => '2026-12-13 11:55 UTC']]);
        $this->apply($morning, $noon);
        $columns = 'id, place_id, last_seen_at, last_response_id, title, price_eur, previous_price_eur, price_changed_at, bumped_at, floor';
        $before = $this->dump($columns);

        $this->apply($late);

        self::assertSame(['first_seen_at' => '2026-12-13 11:00:00', 'last_seen_at' => '2026-12-13 12:00:00'], $this->listing('X', 'first_seen_at, last_seen_at'));
        self::assertSame($before, $this->dump($columns), 'No state, no last_seen_at, no price change.');
        self::assertSame(['2026-12-13 11:00:00'], $this->connection->fetchFirstColumn("SELECT p.seen_at FROM price_point p JOIN listing l ON l.id = p.listing_id WHERE l.external_id = 'X'"), 'The price of X was first seen at 11:00.');
        self::assertSame([900, 850], $this->prices('Y'));
    }

    public function testTwoResponsesOfOneSecondAreStillOneBeforeTheOther(): void
    {
        $first = $this->respond('15:00:00.1', [['id' => 'A', 'price' => 900]]);
        $second = $this->respond('15:00:00.2', [['id' => 'A', 'price' => 800]]);

        $this->apply($first, $second, $first);

        self::assertSame(['price_eur' => 800, 'previous_price_eur' => 900, 'last_response_id' => $second], $this->listing('A', 'price_eur, previous_price_eur, last_response_id'));
        self::assertTrue($this->entity('A')->priceDropped());
    }

    public function testAResponseThatTheParserFailedOnIsParsedAgainAfterTheFix(): void
    {
        $this->apply($this->respond('08:00', [['id' => 'Y', 'price' => 900]]));
        $before = $this->dump();
        $this->site->broken = new \UnexpectedValueException('Undefined array key "attributes"');
        $response = $this->respond('10:00', [['id' => 'X', 'price' => 700, 'bumped' => '2026-12-13 09:50 UTC'], ['id' => 'Y', 'price' => 850, 'bumped' => '2026-12-13 09:55 UTC']]);

        self::assertInstanceOf(ParserFailed::class, ($this->apply)($response, new \DateTimeImmutable('2026-12-13 10:00:05 UTC')));
        $error = $this->connection->fetchOne('SELECT parse_error FROM fetch_response WHERE id = ?', [$response]);
        self::assertIsString($error);
        self::assertStringContainsString('Undefined array key "attributes"', $error);
        self::assertSame($before, $this->dump(), 'The listings are untouched.');

        $this->site->broken = null;
        $this->apply($response);

        self::assertSame(['first_seen_at' => '2026-12-13 10:00:00', 'last_seen_at' => '2026-12-13 10:00:00'], $this->listing('X', 'first_seen_at, last_seen_at'));
        self::assertSame(['price_eur' => 850, 'previous_price_eur' => 900, 'price_changed_at' => '2026-12-13 10:00:00'], $this->listing('Y', 'price_eur, previous_price_eur, price_changed_at'));
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM fetch_response WHERE parse_error IS NOT NULL'));
    }

    public function testAResponseParsedAgainWithAnotherPriceSaysOnlyTheNewOne(): void
    {
        $this->site->misreadPrices = 100;
        $response = $this->respond('15:00', [['id' => 'A', 'price' => 900]]);
        $this->apply($response);

        $this->site->misreadPrices = 0;
        $this->apply($response);

        self::assertSame(['price_eur' => 900, 'previous_price_eur' => null, 'price_changed_at' => null], $this->listing('A', 'price_eur, previous_price_eur, price_changed_at'));
        self::assertSame([900], $this->prices('A'));
    }

    public function testApplyingEveryResponseAgainInAnyOrderChangesNothing(): void
    {
        $trnje = [['33', 'Trnje']];
        $responses = [
            $this->respond('08:00', [['id' => 'A', 'price' => 900, 'places' => $trnje], ['id' => 'B', 'price' => 500]]),
            $this->respond('09:00', [['id' => 'A', 'price' => 900, 'bumped' => '2026-12-13 08:55 UTC', 'places' => $trnje], ['id' => 'B', 'price' => 450]]),
            $this->respond('10:00', [['id' => 'C', 'price' => 600, 'places' => [['33', 'Trnje'], ['34', 'Martinovka']]], ['id' => 'A', 'price' => 950, 'places' => $trnje]]),
        ];
        $this->apply(...$responses);
        $before = [$this->dump(), $this->dump('*', 'price_point'), $this->dump('*', 'source_place')];

        $this->apply(...$responses);
        self::assertSame($before, [$this->dump(), $this->dump('*', 'price_point'), $this->dump('*', 'source_place')], 'In the order they were fetched.');
        $this->apply(...array_reverse($responses));
        self::assertSame($before, [$this->dump(), $this->dump('*', 'price_point'), $this->dump('*', 'source_place')], 'Backwards.');

        $this->forgetColumnsAddedLater();
        $this->apply(...$responses);
        self::assertSame($before[0], $this->dump());
    }

    public function testAPlaceWithoutAnIdIsFoundByItsNameUnderItsParent(): void
    {
        $vrbani = [[null, 'Trešnjevka - jug'], [null, 'Vrbani']];
        $this->apply(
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
        $this->site->broken = new SourceBlocked('captcha');
        $response = $this->respond('15:00', [['id' => 'A', 'price' => 900]]);

        try {
            $this->apply($response);
            self::fail('A block is thrown.');
        } catch (SourceBlocked) {
        }

        self::assertSame(SourceBlocked::class.': captcha', $this->connection->fetchOne('SELECT parse_error FROM fetch_response'));
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM listing'));
    }

    public function testABodyThatCannotBeReadIsNoFaultOfTheParser(): void
    {
        $response = $this->respond('15:00', [['id' => 'A', 'price' => 900]]);
        $sha = $this->connection->fetchOne('SELECT body_sha256 FROM fetch_response');
        \assert(\is_string($sha));
        new Filesystem()->dumpFile($this->dir.'/njuskalo/2026-12-13/'.$sha.'.gz', 'damaged');

        try {
            $this->apply($response);
            self::fail('A damaged body stops the apply.');
        } catch (ArchiveUnreadable) {
        }

        self::assertSame([null, null], $this->connection->fetchNumeric('SELECT parsed_at, parse_error FROM fetch_response'), 'The response waits, unparsed and without an error.');
    }

    private function forgetColumnsAddedLater(): void
    {
        $this->connection->executeStatement("UPDATE listing SET floor = NULL, floor_to = NULL, title = ''");
        $this->em->clear();
    }

    /** @param list<array{id: string, price: ?int, bumped?: string, title?: string, previous?: int, places?: list<array{?string, string}>}> $ads */
    private function respond(string $time, array $ads): int
    {
        return $this->archive->store($this->runId, new RawResponse('https://example.invalid/', 200, [], JsonAdapter::body($ads)), new \DateTimeImmutable("2026-12-13 $time UTC"));
    }

    private function apply(int ...$responses): void
    {
        foreach ($responses as $response) {
            ($this->apply)($response, new \DateTimeImmutable('2026-12-13 18:00 UTC'));
        }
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

    private function dump(string $columns = '*', string $table = 'listing'): string
    {
        return json_encode($this->connection->fetchAllAssociative("SELECT $columns FROM $table ORDER BY id"), \JSON_THROW_ON_ERROR);
    }
}
