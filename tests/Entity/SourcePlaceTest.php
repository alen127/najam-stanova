<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Scraper\PlaceRef;
use App\Scraper\Source;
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

    private static function city(): Location
    {
        return new Location(LocationKind::City, 'Zagreb', 'osm:n1551865419', new Location(LocationKind::County, 'Grad Zagreb', 'osm:r226224'));
    }
}
