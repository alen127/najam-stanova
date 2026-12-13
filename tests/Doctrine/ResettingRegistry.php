<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;

/** The app's registry, which counts the managers it replaces and runs $beforeReset before it replaces one. */
final class ResettingRegistry implements ManagerRegistry
{
    public int $resets = 0;

    /** @param \Closure(): void $beforeReset */
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly \Closure $beforeReset,
    ) {
    }

    public function resetManager(?string $name = null): ObjectManager
    {
        ++$this->resets;
        ($this->beforeReset)();

        return $this->registry->resetManager($name);
    }

    public function getDefaultConnectionName(): string
    {
        return $this->registry->getDefaultConnectionName();
    }

    public function getConnection(?string $name = null): object
    {
        return $this->registry->getConnection($name);
    }

    public function getConnections(): array
    {
        return $this->registry->getConnections();
    }

    public function getConnectionNames(): array
    {
        return $this->registry->getConnectionNames();
    }

    public function getDefaultManagerName(): string
    {
        return $this->registry->getDefaultManagerName();
    }

    public function getManager(?string $name = null): ObjectManager
    {
        return $this->registry->getManager($name);
    }

    public function getManagers(): array
    {
        return $this->registry->getManagers();
    }

    public function getManagerNames(): array
    {
        return $this->registry->getManagerNames();
    }

    public function getRepository(string $persistentObject, ?string $persistentManagerName = null): ObjectRepository
    {
        return $this->registry->getRepository($persistentObject, $persistentManagerName);
    }

    public function getManagerForClass(string $class): ?ObjectManager
    {
        return $this->registry->getManagerForClass($class);
    }
}
