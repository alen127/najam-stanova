<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Repository\FetchResponseRepository;
use App\Tests\Factory\FetchResponseFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class FetchResponseRepositoryTest extends KernelTestCase
{
    public function testADateInAnotherTimezoneThanUtcIsTheSameInstant(): void
    {
        FetchResponseFactory::createOne(['fetchedAt' => new \DateTimeImmutable('2026-12-13 11:30 UTC')]);
        $responses = self::getContainer()->get(FetchResponseRepository::class);

        self::assertCount(0, $responses->findWithBodyFetchedBefore(new \DateTimeImmutable('2026-12-13 12:00 Europe/Zagreb')));
        self::assertCount(1, $responses->findWithBodyFetchedBefore(new \DateTimeImmutable('2026-12-13 13:00 Europe/Zagreb')));
    }
}
