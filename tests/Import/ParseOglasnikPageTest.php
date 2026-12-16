<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Archive\ResponseArchive;
use App\Import\ResponseParser;
use App\Scraper\ParsedPage;
use App\Scraper\RawResponse;
use App\Tests\Factory\FetchRunFactory;
use App\Tests\Story\ZagrebStory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ParseOglasnikPageTest extends KernelTestCase
{
    public function testTheZagrebPageBecomesOneHundredListingsEachWithItsPlaceAndItsDetail(): void
    {
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        $archive = $container->get(ResponseArchive::class);
        $parser = $container->get(ResponseParser::class);
        new Filesystem()->remove($container->getParameter('app.archive.dir'));
        $run = FetchRunFactory::createOne(['place' => ZagrebStory::oglasnik()]);
        $body = (string) file_get_contents(__DIR__.'/../fixtures/oglasnik/zagreb.html');
        $response = $archive->store($run, new RawResponse('https://oglasnik.hr/stanovi-najam?page=1', 200, [], $body), new \DateTimeImmutable('2026-12-13 15:00 UTC'));

        $page = $parser->parse($response, new \DateTimeImmutable('2026-12-13 15:00:01 UTC'));
        self::assertInstanceOf(ParsedPage::class, $page);
        self::assertCount(100, $page->listings);

        // The adapter's counts for this page: 98 listings name two places below Zagreb, 1 names one and 1 none.
        self::assertSame(
            [[0, 1], [1, 1], [2, 98]],
            $connection->fetchAllNumeric(<<<'SQL'
                SELECT CASE WHEN p.parent_id IS NULL THEN 0 WHEN parent.parent_id IS NULL THEN 1 ELSE 2 END depth, COUNT(*)
                FROM listing l JOIN source_place p ON p.id = l.place_id LEFT JOIN source_place parent ON parent.id = p.parent_id
                WHERE l.source = 'oglasnik' GROUP BY depth ORDER BY depth
                SQL),
        );
        self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM listing l JOIN source_place p ON p.id = l.place_id WHERE p.location_id <> ?', [ZagrebStory::city()->id]), 'Every listing is in Zagreb until its place is mapped.');
        self::assertSame([100, 100], $connection->fetchNumeric("SELECT COUNT(*), COUNT(d.description) FROM listing l JOIN listing_detail d ON d.listing_id = l.id AND d.response_id = ? WHERE l.source = 'oglasnik'", [$response->id]));

        $tables = ['listing', 'listing_detail', 'price_point', 'source_place'];
        $before = array_map(fn (string $table): string => $this->dump($connection, $table), $tables);
        $parser->parse($response, new \DateTimeImmutable('2026-12-13 16:00 UTC'));
        self::assertSame($before, array_map(fn (string $table): string => $this->dump($connection, $table), $tables), 'Parsing the page again changes nothing.');
    }

    private function dump(Connection $connection, string $table): string
    {
        return json_encode($connection->fetchAllAssociative("SELECT * FROM $table ORDER BY id"), \JSON_THROW_ON_ERROR);
    }
}
