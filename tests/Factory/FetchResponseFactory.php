<?php

declare(strict_types=1);

namespace App\Tests\Factory;

use App\Entity\FetchResponse;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * A row without a body in the archive: ResponseArchive::store() writes both.
 *
 * @extends PersistentObjectFactory<FetchResponse>
 */
final class FetchResponseFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return FetchResponse::class;
    }

    protected function defaults(): array
    {
        return [
            'run' => FetchRunFactory::new(),
            'url' => self::faker()->url(),
            'status' => 200,
            'headers' => [],
            'bodySha256' => hash('sha256', self::faker()->text()),
            'fetchedAt' => \DateTimeImmutable::createFromMutable(self::faker()->dateTime()),
        ];
    }
}
