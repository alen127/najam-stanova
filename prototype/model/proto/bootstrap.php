<?php

declare(strict_types=1);

// The entity manager that every script here uses, set up as the app should be.

use App\Doctrine\ConfigureSqlite;
use App\Doctrine\Managers;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;

require_once __DIR__.'/autoload.php';

/**
 * @param ?string      $path a database file; null is a database in memory
 * @param list<string> $more folders of entities besides src/Entity
 */
function entityManager(?string $path = null, array $more = []): EntityManager
{
    $config = ORMSetup::createAttributeMetadataConfig([__DIR__.'/src/Entity', ...$more], true);
    $config->enableNativeLazyObjects(true);
    $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER));
    // The default of ORM 4, and what ORM 3.8 asks for with a deprecation. `doctrine.orm.use_schema_editor_api: true` in the app.
    $config->setUseSchemaEditorApi(true);
    $config->setMiddlewares([new ConfigureSqlite()]);

    return new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite'] + (null === $path ? ['memory' => true] : ['path' => $path]), $config), $config);
}

/**
 * The managers of a database file: a new entity manager, on a new connection, whenever one is needed.
 * Not for a database in memory, which is gone with its connection.
 */
function managers(string $path): Managers
{
    return new Managers(static fn (): EntityManager => entityManager($path));
}
