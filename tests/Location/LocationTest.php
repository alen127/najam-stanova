<?php

declare(strict_types=1);

namespace App\Tests\Location;

use App\Entity\Location;
use App\Entity\LocationKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class LocationTest extends TestCase
{
    #[TestWith(['osm:r226224'])]
    #[TestWith(['osm:w1070593462'])]
    #[TestWith(['osm:n1551865419'])]
    #[TestWith(['manual:zagreb-okolica'])]
    public function testARefSaysWhereTheLocationComesFrom(string $ref): void
    {
        self::assertSame($ref, new Location(LocationKind::County, 'x', $ref)->ref);
    }

    #[TestWith(['x-1'])]
    #[TestWith(['226224'])]
    #[TestWith(['osm:226224'])]
    #[TestWith(['osm:x226224'])]
    #[TestWith(['dgu:17'])]
    #[TestWith(['manual:Zagreb Okolica'])]
    #[TestWith([''])]
    public function testARefFromNowhereIsRefused(string $ref): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Location(LocationKind::County, 'x', $ref);
    }

    /** @return iterable<string, array{LocationKind, ?LocationKind}> */
    public static function wrongParents(): iterable
    {
        yield 'a city without a parent' => [LocationKind::City, null];
        yield 'a county in a county' => [LocationKind::County, LocationKind::County];
        yield 'a city in a district' => [LocationKind::City, LocationKind::District];
        yield 'a district in a district' => [LocationKind::District, LocationKind::District];
    }

    #[DataProvider('wrongParents')]
    public function testEveryLocationButACountyIsInABroaderOne(LocationKind $kind, ?LocationKind $parentKind): void
    {
        $parent = null === $parentKind ? null : self::location($parentKind);

        $this->expectException(\InvalidArgumentException::class);
        new Location($kind, 'x', 'manual:x', $parent);
    }

    public function testALevelCanBeSkipped(): void
    {
        $county = self::location(LocationKind::County);

        self::assertSame($county, new Location(LocationKind::Neighbourhood, 'x', 'manual:x', $county)->parent);
    }

    private static function location(LocationKind $kind): Location
    {
        $county = new Location(LocationKind::County, 'county', 'manual:county');

        return LocationKind::County === $kind ? $county : new Location($kind, 'parent', 'manual:parent', $county);
    }
}
