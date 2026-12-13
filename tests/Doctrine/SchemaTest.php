<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A mapping that SQLite cannot hold as written makes every later diff, and so every generated migration,
 * alter tables that did not change.
 */
final class SchemaTest extends KernelTestCase
{
    public function testTheDiffRightAfterCreatingTheSchemaIsEmpty(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);

        TestSchema::recreate($em);

        self::assertSame([], new SchemaTool($em)->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata()));
    }
}
