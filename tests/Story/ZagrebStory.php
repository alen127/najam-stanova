<?php

declare(strict_types=1);

namespace App\Tests\Story;

use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Source\Source;
use App\Tests\Factory\LocationFactory;
use App\Tests\Factory\SourcePlaceFactory;
use Zenstruck\Foundry\Story;

/**
 * Zagreb as app:locations:seed leaves it, without the districts: the county, the city and the watched place of
 * each site, in the order of the seed.
 *
 * @method static Location    city()
 * @method static SourcePlace oglasnik()
 * @method static SourcePlace njuskalo()
 * @method static SourcePlace index()
 */
final class ZagrebStory extends Story
{
    public function build(): void
    {
        $county = LocationFactory::createOne(['name' => 'Grad Zagreb', 'ref' => 'osm:r226224']);
        $city = LocationFactory::createOne(['kind' => LocationKind::City, 'name' => 'Zagreb', 'ref' => 'osm:n1551865419', 'parent' => $county]);
        $this->addState('city', $city);
        $watched = ['location' => $city, 'name' => 'Grad Zagreb', 'watched' => true];
        $this->addState('oglasnik', SourcePlaceFactory::createOne(['source' => Source::Oglasnik, 'externalId' => '7442'] + $watched));
        $this->addState('njuskalo', SourcePlaceFactory::createOne(['source' => Source::Njuskalo, 'externalId' => '1153'] + $watched));
        $this->addState('index', SourcePlaceFactory::createOne(['source' => Source::Index, 'externalId' => '056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb'] + $watched));
    }
}
