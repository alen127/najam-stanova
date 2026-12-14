<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The entity manager in use, and the one way to write with it.
 *
 * Doctrine closes an entity manager when a transaction fails. So nothing keeps an entity across write(): a
 * service takes ids and finds the entities again inside.
 *
 * The registry replaces a closed manager in place: the manager is a lazy object, and resetManager() resets that
 * object. So a repository keeps the manager in use, and it reads inside write() with the manager that write() gives.
 */
final readonly class Managers
{
    private const int ATTEMPTS = 3;

    public function __construct(private ManagerRegistry $registry)
    {
    }

    public function current(): EntityManagerInterface
    {
        $em = $this->registry->getManager();
        \assert($em instanceof EntityManagerInterface);

        return $em;
    }

    /**
     * One write transaction. SQLite has one writer at a time: when another process holds the database, the
     * transaction is tried again with a new manager. Any other failure is thrown as it is, and the manager
     * that current() gives after it is open, so the caller can still record what went wrong.
     *
     * @template T
     *
     * @param callable(EntityManagerInterface): T $write
     *
     * @return T
     */
    public function write(callable $write): mixed
    {
        for ($attempt = 1;; ++$attempt) {
            $em = $this->current();
            try {
                return $em->wrapInTransaction(static fn (): mixed => $write($em));
            } catch (\Throwable $e) {
                $em->close();
                // The new manager gets a new connection. DBAL counts a transaction before its BEGIN runs, so after
                // a BEGIN that found the database busy the old connection would take the next BEGIN for a savepoint.
                // https://github.com/doctrine/dbal/issues/7371#issuecomment-5889944684
                $em->getConnection()->close();
                $this->registry->resetManager();
                if (!$e instanceof RetryableException || self::ATTEMPTS === $attempt) {
                    throw $e;
                }
            }
        }
    }
}
