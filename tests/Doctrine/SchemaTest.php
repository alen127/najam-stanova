<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\Schema;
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

        self::assertSame([], new SchemaTool($em)->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata()));
    }

    public function testEveryForeignKeyHasAName(): void
    {
        foreach ($this->schema()->getTables() as $table) {
            foreach ($table->getForeignKeys() as $key) {
                self::assertNotNull($key->getObjectName(), \sprintf(
                    'Name the foreign key of %s(%s) with #[ORM\\JoinColumn(foreignKeyName: ...)]. With two unnamed foreign keys, DBAL 4.6 reports the table as changed on every diff: https://github.com/doctrine/dbal/issues/7630.',
                    $table->getObjectName()->toString(),
                    self::columns($key),
                ));
            }
        }
    }

    public function testNoForeignKeyHasAnActionOnDelete(): void
    {
        foreach ($this->schema()->getTables() as $table) {
            foreach ($table->getForeignKeys() as $key) {
                self::assertContains($key->getOnDeleteAction(), [ReferentialAction::NO_ACTION, ReferentialAction::RESTRICT], \sprintf(
                    'Remove onDelete from the foreign key of %s(%s). DBAL changes a SQLite table by rebuilding it, and DROP TABLE runs the foreign key actions of the rows it deletes (https://www.sqlite.org/foreignkeys.html#fk_schemacommands). So a rebuild of the referenced table would empty or change this table, and the migration would report success. Delete the rows in code instead.',
                    $table->getObjectName()->toString(),
                    self::columns($key),
                ));
            }
        }
    }

    public function testNoMigrationAddsAConstraintThatDbalDoesNotModel(): void
    {
        foreach (glob(\dirname(__DIR__, 2).'/src/Migrations/*.php') ?: [] as $file) {
            self::assertSame(0, preg_match('/\bCHECK\s*\(|\bON\s+DELETE\s+(CASCADE|SET)\b/i', (string) file_get_contents($file)), \sprintf(
                '%s adds a CHECK constraint or an ON DELETE action. DBAL does not model CHECK, so the next rebuild of the table drops it without a word: let an enum mapping refuse a value instead. An ON DELETE action empties or changes this table when a migration rebuilds the referenced one.',
                basename($file),
            ));
        }
    }

    public function testTheTestsRunWithTheForeignKeysOnAfterTheReset(): void
    {
        self::assertSame(1, self::getContainer()->get(Connection::class)->fetchOne('PRAGMA foreign_keys'));
    }

    private function schema(): Schema
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);

        return new SchemaTool($em)->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata());
    }

    private static function columns(ForeignKeyConstraint $key): string
    {
        return implode(', ', array_map(static fn (UnqualifiedName $column): string => $column->toString(), $key->getReferencingColumnNames()));
    }
}
