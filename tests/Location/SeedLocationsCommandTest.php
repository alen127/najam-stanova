<?php

declare(strict_types=1);

namespace App\Tests\Location;

use App\Tests\Doctrine\TestSchema;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class SeedLocationsCommandTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        TestSchema::recreate(self::getContainer()->get(EntityManagerInterface::class));
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testItSeedsZagrebAndTheWatchedPlacesOfTheSites(): void
    {
        $this->seed();

        self::assertSame(
            [['county', 'Grad Zagreb', 'osm:r226224', null], ['city', 'Zagreb', 'osm:n1551865419', 'osm:r226224']],
            $this->connection->fetchAllNumeric("SELECT l.kind, l.name, l.ref, p.ref FROM location l LEFT JOIN location p ON p.id = l.parent_id WHERE l.kind <> 'district' ORDER BY l.id"),
        );
        $districts = $this->connection->fetchFirstColumn("SELECT l.name FROM location l JOIN location p ON p.id = l.parent_id WHERE l.kind = 'district' AND p.ref = 'osm:n1551865419' ORDER BY l.name");
        self::assertCount(17, $districts);
        self::assertContains('Trešnjevka - jug', $districts);
        self::assertContains('Gornji grad - Medveščak', $districts);
        self::assertSame([17], $this->connection->fetchFirstColumn("SELECT COUNT(*) FROM location WHERE kind = 'district'"));
        self::assertSame(
            [
                ['oglasnik', '7442', 'Grad Zagreb', null, 1, 1, 'osm:n1551865419'],
                ['njuskalo', '1153', 'Grad Zagreb', null, 1, 1, 'osm:n1551865419'],
                ['index', '056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb', 'Grad Zagreb', null, 1, 1, 'osm:n1551865419'],
            ],
            $this->connection->fetchAllNumeric('SELECT s.source, s.external_id, s.name, s.parent_id, s.mapped, s.watched, l.ref FROM source_place s JOIN location l ON l.id = s.location_id ORDER BY s.id'),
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
