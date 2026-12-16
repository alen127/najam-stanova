<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Repository\DetailClaimRepository;
use App\Scraper\Source;
use App\Tests\Doctrine\SecondConnection;
use App\Tests\Factory\FetchRunFactory;
use App\Tests\Factory\SourcePlaceFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DetailClaimRepositoryTest extends KernelTestCase
{
    public function testAListingIsClaimedOncePerSiteWhicheverRunAsks(): void
    {
        $claims = self::getContainer()->get(DetailClaimRepository::class);
        $zagreb = FetchRunFactory::createOne(['place' => SourcePlaceFactory::new(['source' => Source::Njuskalo])]);
        $varazdin = FetchRunFactory::createOne(['place' => SourcePlaceFactory::new(['source' => Source::Njuskalo])]);
        $index = FetchRunFactory::createOne(['place' => SourcePlaceFactory::new(['source' => Source::Index])]);

        self::assertSame(
            [true, false, false, true],
            [
                $claims->claim($zagreb, Source::Njuskalo, '4711'),
                $claims->claim($zagreb, Source::Njuskalo, '4711'),
                $claims->claim($varazdin, Source::Njuskalo, '4711'),
                $claims->claim($index, Source::Index, '4711'),
            ],
        );
    }

    public function testAClaimIsCommittedBeforeTheRequest(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $run = FetchRunFactory::createOne(['place' => SourcePlaceFactory::new(['source' => Source::Index])]);

        self::getContainer()->get(DetailClaimRepository::class)->claim($run, Source::Index, '7727451');

        self::assertSame([['index', '7727451', $run->id]], SecondConnection::open($connection)->fetchAllNumeric('SELECT source, external_id, run_id FROM detail_claim'));
    }
}
