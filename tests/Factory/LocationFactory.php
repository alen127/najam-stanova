<?php

declare(strict_types=1);

namespace App\Tests\Factory;

use App\Entity\Location;
use App\Entity\LocationKind;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * A county by default: every other kind needs a broader parent.
 *
 * @extends PersistentObjectFactory<Location>
 */
final class LocationFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Location::class;
    }

    protected function defaults(): array
    {
        return [
            'kind' => LocationKind::County,
            'name' => self::faker()->city(),
            'ref' => 'osm:r'.self::faker()->unique()->randomNumber(9),
        ];
    }
}
