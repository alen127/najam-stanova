<?php

declare(strict_types=1);

namespace App\Tests\Factory;

use App\Scraper\ListingData;
use Zenstruck\Foundry\ObjectFactory;

/** @extends ObjectFactory<ListingData> */
final class ListingDataFactory extends ObjectFactory
{
    public static function class(): string
    {
        return ListingData::class;
    }

    protected function defaults(): array
    {
        $id = (string) self::faker()->unique()->randomNumber(7);

        return [
            'externalId' => $id,
            'url' => 'https://oglasnik.hr/stanovi-najam/oglas-'.$id,
            'title' => self::faker()->sentence(3),
            'places' => [],
            'priceEur' => self::faker()->numberBetween(200, 2000),
            'previousPriceEur' => null,
            'areaM2' => (float) self::faker()->numberBetween(20, 120),
            'rooms' => (float) self::faker()->numberBetween(0, 5),
            'floor' => null,
            'floorTo' => null,
            'lat' => null,
            'lon' => null,
            'precision' => null,
            'privateSeller' => false,
            'photoUrl' => null,
            'publishedAt' => null,
            'bumpedAt' => \DateTimeImmutable::createFromMutable(self::faker()->dateTime()),
            'promoted' => false,
        ];
    }
}
