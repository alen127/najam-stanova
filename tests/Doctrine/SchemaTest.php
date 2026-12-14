<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * A mapping that SQLite cannot hold as written makes every later diff, and so every generated migration,
 * alter tables that did not change.
 */
#[ResetDatabase]
final class SchemaTest extends KernelTestCase
{
    public function testTheDiffRightAfterCreatingTheSchemaIsEmpty(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);

        self::assertSame([], new SchemaTool($em)->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata()));
    }

    public function testTheTestsRunWithTheForeignKeysOnAfterTheReset(): void
    {
        self::assertSame(1, self::getContainer()->get(Connection::class)->fetchOne('PRAGMA foreign_keys'));
    }
}
