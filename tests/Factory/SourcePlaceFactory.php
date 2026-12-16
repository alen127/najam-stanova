<?php

declare(strict_types=1);

namespace App\Tests\Factory;

use App\Entity\SourcePlace;
use App\Scraper\Source;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/** @extends PersistentObjectFactory<SourcePlace> */
final class SourcePlaceFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return SourcePlace::class;
    }

    protected function defaults(): array
    {
        return [
            'source' => Source::Oglasnik,
            'externalId' => (string) self::faker()->unique()->randomNumber(6),
            'name' => self::faker()->city(),
            'parent' => null,
            'location' => LocationFactory::new(),
        ];
    }
}
