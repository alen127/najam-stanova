<?php

declare(strict_types=1);

namespace App\Tests\Factory;

use App\Entity\FetchRun;
use App\Fetch\FetchMode;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/** @extends PersistentObjectFactory<FetchRun> */
final class FetchRunFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return FetchRun::class;
    }

    protected function defaults(): array
    {
        return [
            'place' => SourcePlaceFactory::new(),
            'mode' => FetchMode::Newest,
            'fromPage' => 1,
            'startedAt' => \DateTimeImmutable::createFromMutable(self::faker()->dateTime()),
        ];
    }
}
