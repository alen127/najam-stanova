<?php

declare(strict_types=1);

namespace App\Tests\Factory;

use App\Entity\Listing;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/** @extends PersistentObjectFactory<Listing> */
final class ListingFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Listing::class;
    }

    protected function defaults(): array
    {
        return [
            'place' => SourcePlaceFactory::new(),
            'data' => ListingDataFactory::new(),
            'response' => FetchResponseFactory::new(),
        ];
    }
}
