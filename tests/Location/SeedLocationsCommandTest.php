<?php

declare(strict_types=1);

namespace App\Tests\Location;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class SeedLocationsCommandTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testItSeedsZagrebAndTheWatchedPlacesOfTheSites(): void
    {
        $this->seed();

        self::assertSame(
            [['county', 'Grad Zagreb', 'osm:r226224', null], ['city', 'Zagreb', 'osm:n1551865419', 'osm:r226224']],
            $this->connection->fetchAllNumeric("SELECT l.kind, l.name, l.ref, p.ref FROM location l LEFT JOIN location p ON p.id = l.parent_id WHERE 'osm:r226224' IN (l.ref, p.ref) AND l.kind <> 'district' ORDER BY l.id"),
        );
        $districts = $this->connection->fetchFirstColumn("SELECT l.name FROM location l JOIN location p ON p.id = l.parent_id WHERE l.kind = 'district' AND p.ref = 'osm:n1551865419' ORDER BY l.name");
        self::assertCount(17, $districts);
        self::assertContains('Trešnjevka - jug', $districts);
        self::assertContains('Gornji grad - Medveščak', $districts);
        self::assertSame(
            [
                ['oglasnik', '7442', 'Grad Zagreb', null, 1, 1, 'osm:n1551865419'],
                ['njuskalo', '1153', 'Grad Zagreb', null, 1, 1, 'osm:n1551865419'],
                ['index', '056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb', 'Grad Zagreb', null, 1, 1, 'osm:n1551865419'],
            ],
            $this->connection->fetchAllNumeric("SELECT s.source, s.external_id, s.name, s.parent_id, s.mapped, s.watched, l.ref FROM source_place s JOIN location l ON l.id = s.location_id WHERE l.ref = 'osm:n1551865419' ORDER BY s.id"),
        );
    }

    public function testEveryOtherCityIsInItsCountyAndHasAPlaceBelowTheCountyOfEachSite(): void
    {
        $this->seed();

        self::assertSame(
            [
                ['Osječko-baranjska županija', 'osm:r222646', 'Osijek', 'osm:r8309777', 15],
                ['Primorsko-goranska županija', 'osm:r226452', 'Rijeka', 'osm:r2260028', 34],
                ['Splitsko-dalmatinska županija', 'osm:r226749', 'Split', 'osm:r2826807', 27],
                ['Varaždinska županija', 'osm:r226210', 'Varaždin', 'osm:r8427892', 0],
                ['Zadarska županija', 'osm:r226726', 'Zadar', 'osm:r5404230', 24],
            ],
            $this->connection->fetchAllNumeric(<<<'SQL'
                SELECT county.name, county.ref, city.name, city.ref, (SELECT COUNT(*) FROM location d WHERE d.parent_id = city.id AND d.kind = 'district')
                FROM location city JOIN location county ON county.id = city.parent_id AND county.kind = 'county' AND county.parent_id IS NULL
                WHERE city.kind = 'city' AND city.ref <> 'osm:n1551865419' ORDER BY city.name
                SQL),
        );
        self::assertContains('Gornji grad', $this->connection->fetchFirstColumn("SELECT l.name FROM location l JOIN location p ON p.id = l.parent_id WHERE p.ref = 'osm:r8309777'"));

        // The city's place, its parent the county's place: each mapped to our location of the same level.
        self::assertSame(
            [
                ['Osijek', 'oglasnik', '3920', 'Osječko-baranjska', '4122', 'Osijek', 1],
                ['Osijek', 'njuskalo', '1160', 'Osječko-baranjska', '1451', 'Osijek', 0],
                ['Osijek', 'index', '3973c61f-599d-472e-b5fa-9a65b98c7932', 'Osječko-baranjska', 'bd972dcf-a9f4-471b-89e5-c0e4c4117f43', 'Osijek', 1],
                ['Rijeka', 'oglasnik', '4559', 'Primorsko-goranska', '5027', 'Rijeka', 1],
                ['Rijeka', 'njuskalo', '1162', 'Primorsko-goranska', '1511', 'Rijeka', 0],
                ['Rijeka', 'index', '95c57539-6835-4b89-8ddd-a5de2100686e', 'Primorsko-goranska', '36bd1dbc-f301-4ae7-988e-171765d599f7', 'Rijeka', 1],
                ['Split', 'oglasnik', '5677', 'Splitsko-dalmatinska', '5975', 'Split', 1],
                ['Split', 'njuskalo', '1164', 'Splitsko-dalmatinska', '1578', 'Split', 0],
                ['Split', 'index', '191f5ede-cf31-4c40-b353-257a9061462e', 'Splitsko-dalmatinska', '52eb9db8-6dc1-4ed5-acf7-e1669df05240', 'Split', 1],
                ['Varaždin', 'oglasnik', '6416', 'Varaždinska', '6679', 'Varaždin', 1],
                ['Varaždin', 'njuskalo', '1166', 'Varaždinska', '1638', 'Varaždin', 1],
                ['Varaždin', 'index', 'c467424b-456c-4b52-ab98-91403c171311', 'Varaždinska', '807eafa8-1961-4a33-b76e-f546a88dd8be', 'Varaždin', 1],
                ['Zadar', 'oglasnik', '7149', 'Zadarska', '7383', 'Zadar', 1],
                ['Zadar', 'njuskalo', '1169', 'Zadarska', '1725', 'Zadar', 0],
                ['Zadar', 'index', '488cb05a-6ead-4858-896b-3aa5721fe41a', 'Zadarska', '244264d1-e2bf-42f4-8f4d-3a5a2c268133', 'Zadar', 1],
            ],
            $this->connection->fetchAllNumeric(<<<'SQL'
                SELECT city.name, place.source, county_place.external_id, county_place.name, place.external_id, place.name, place.watched
                FROM source_place place
                JOIN location city ON city.id = place.location_id AND city.kind = 'city'
                JOIN source_place county_place ON county_place.id = place.parent_id AND county_place.parent_id IS NULL AND county_place.watched = 0
                JOIN location county ON county.id = county_place.location_id AND county.id = city.parent_id
                ORDER BY city.name, place.id
                SQL),
        );
    }

    public function testSeedingAgainSetsTheWatchedFlagsOfTheDataFiles(): void
    {
        $this->seed();
        $this->connection->executeStatement("UPDATE source_place SET watched = 1 - watched WHERE source = 'njuskalo'");
        // A later seed is another process, which reads the rows again.
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->seed();

        self::assertSame(
            [['1153', 1], ['1160', 0], ['1162', 0], ['1164', 0], ['1166', 0], ['1169', 0], ['1451', 0], ['1511', 0], ['1578', 0], ['1638', 1], ['1725', 0]],
            $this->connection->fetchAllNumeric("SELECT external_id, watched FROM source_place WHERE source = 'njuskalo' ORDER BY external_id"),
        );
    }

    public function testSeedingAgainChangesNothing(): void
    {
        $this->seed();
        $first = $this->rows();

        self::assertStringContainsString('0 rows created', $this->seed());
        self::assertSame($first, $this->rows());
    }

    private function seed(): string
    {
        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('app:locations:seed'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        return $tester->getDisplay();
    }

    /** @return list<list<mixed>> */
    private function rows(): array
    {
        return [
            ...$this->connection->fetchAllNumeric('SELECT * FROM location ORDER BY id'),
            ...$this->connection->fetchAllNumeric('SELECT * FROM source_place ORDER BY id'),
        ];
    }
}
