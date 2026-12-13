<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The entity manager in use, and the one way to write with it. In the app this is Doctrine's ManagerRegistry
 * (getManager() and resetManager()).
 *
 * Doctrine closes an entity manager when a transaction fails. So nothing keeps an entity across write(): a
 * service takes ids and finds the entities again inside.
 */
final class Managers
{
    private const int ATTEMPTS = 3;

    private EntityManagerInterface $current;

    /** @param \Closure(): EntityManagerInterface $open */
    public function __construct(private readonly \Closure $open)
    {
        $this->current = $open();
    }

    public function current(): EntityManagerInterface
    {
        return $this->current;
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
            $em = $this->current;
            try {
                return $em->wrapInTransaction(static fn (): mixed => $write($em));
            } catch (\Throwable $e) {
                $em->close();
                $this->current = ($this->open)();
                if (!$e instanceof RetryableException || self::ATTEMPTS === $attempt) {
                    throw $e;
                }
            }
        }
    }
}
