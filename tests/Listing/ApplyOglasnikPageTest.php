<?php

declare(strict_types=1);

namespace App\Tests\Listing;

use App\Doctrine\Managers;
use App\Entity\FetchRun;
use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Source\ApplyResponse;
use App\Source\FetchMode;
use App\Source\ListingStore;
use App\Source\OglasnikAdapter;
use App\Source\RawResponse;
use App\Source\ResponseArchive;
use App\Source\Source;
use App\Tests\Doctrine\TestSchema;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;

final class ApplyOglasnikPageTest extends KernelTestCase
{
    public function testTheZagrebPageBecomesOneHundredListingsEachWithItsPlace(): void
    {
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        $archive = $container->get(ResponseArchive::class);
        // The container drops ApplyResponse until a service uses it (U6), so the test wires it as the container does.
        $apply = new ApplyResponse($container->get(Managers::class), $archive, new ListingStore(), [new OglasnikAdapter(new MockHttpClient())]);
        new Filesystem()->remove($container->getParameter('app.archive.dir'));
        TestSchema::recreate($em);
        $zagreb = new Location(LocationKind::County, 'Grad Zagreb', 'osm:r226224');
        $place = new SourcePlace(Source::Oglasnik, '7442', 'Grad Zagreb', null, $zagreb, watched: true);
        $run = new FetchRun($place, FetchMode::Newest, 1, new \DateTimeImmutable('2026-12-13 14:59 UTC'));
        array_map($em->persist(...), [$zagreb, $place, $run]);
        $em->flush();
        $body = (string) file_get_contents(__DIR__.'/../fixtures/oglasnik/zagreb.html');
        $response = $archive->store($run->id ?? throw new \LogicException(), new RawResponse('https://oglasnik.hr/stanovi-najam?page=1', 200, [], $body), new \DateTimeImmutable('2026-12-13 15:00 UTC'));

        $page = $apply($response, new \DateTimeImmutable('2026-12-13 15:00:01 UTC'));
        self::assertNotNull($page);
        self::assertCount(100, $page->items);

        // The adapter's counts for this page: 98 listings name two places below Zagreb, 1 names one and 1 none.
        self::assertSame(
            [[0, 1], [1, 1], [2, 98]],
            $connection->fetchAllNumeric(<<<'SQL'
                SELECT CASE WHEN p.parent_id IS NULL THEN 0 WHEN parent.parent_id IS NULL THEN 1 ELSE 2 END depth, COUNT(*)
                FROM listing l JOIN source_place p ON p.id = l.place_id LEFT JOIN source_place parent ON parent.id = p.parent_id
                WHERE l.source = 'oglasnik' GROUP BY depth ORDER BY depth
                SQL),
        );
        self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM listing l JOIN source_place p ON p.id = l.place_id WHERE p.location_id <> ?', [$zagreb->id]), 'Every listing is in Zagreb until its place is mapped.');

        $before = [$this->dump($connection, 'listing'), $this->dump($connection, 'price_point'), $this->dump($connection, 'source_place')];
        $apply($response, new \DateTimeImmutable('2026-12-13 16:00 UTC'));
        self::assertSame($before, [$this->dump($connection, 'listing'), $this->dump($connection, 'price_point'), $this->dump($connection, 'source_place')], 'Applying the page again changes nothing.');
    }

    private function dump(Connection $connection, string $table): string
    {
        return json_encode($connection->fetchAllAssociative("SELECT * FROM $table ORDER BY id"), \JSON_THROW_ON_ERROR);
    }
}
