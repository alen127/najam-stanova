<?php

declare(strict_types=1);

namespace App\Tests\Location;

use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Source\PlaceRef;
use App\Source\Source;
use PHPUnit\Framework\TestCase;

final class SourcePlaceTest extends TestCase
{
    public function testADiscoveredPlaceIsUnmappedAndInTheLocationOfItsParent(): void
    {
        $city = self::city();
        $zagreb = new SourcePlace(Source::Oglasnik, '7442', 'Grad Zagreb', null, $city, watched: true);

        $place = SourcePlace::discovered($zagreb, new PlaceRef('7468', 'Trnje'));

        self::assertFalse($place->mapped);
        self::assertSame($city, $place->location);
        self::assertSame(Source::Oglasnik, $place->source);
        self::assertFalse($place->watched);
        self::assertSame([0, 1], [$zagreb->depth(), $place->depth()]);
    }

    public function testMappingAPlaceMovesTheUnmappedPlacesBelowItAndLeavesTheMappedOnes(): void
    {
        $city = self::city();
        $trnje = new Location(LocationKind::District, 'Trnje', 'osm:r2630157', $city);
        $maksimir = new Location(LocationKind::District, 'Maksimir', 'osm:r2365257', $city);
        $zagreb = new SourcePlace(Source::Oglasnik, '7442', 'Grad Zagreb', null, $city, watched: true);
        $district = SourcePlace::discovered($zagreb, new PlaceRef('1', 'Trnje'));
        $unmapped = SourcePlace::discovered($district, new PlaceRef('2', 'Savica'));
        $mapped = SourcePlace::discovered($district, new PlaceRef('3', 'Somewhere else'));
        $mapped->mapTo($maksimir);

        $district->mapTo($trnje);

        self::assertTrue($district->mapped);
        self::assertSame($trnje, $district->location);
        self::assertFalse($unmapped->mapped);
        self::assertSame($trnje, $unmapped->location);
        self::assertSame($maksimir, $mapped->location);
        self::assertSame($city, $zagreb->location);
    }

    private static function city(): Location
    {
        return new Location(LocationKind::City, 'Zagreb', 'osm:n1551865419', new Location(LocationKind::County, 'Grad Zagreb', 'osm:r226224'));
    }
}
