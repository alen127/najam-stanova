<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\Exception;

/**
 * DBAL counts a transaction before its BEGIN runs. After a BEGIN that failed, such as one that found SQLite busy,
 * the next beginTransaction() would only create a savepoint, and its writes would run without the write lock.
 * Closing the connection resets the count, and the next query connects again.
 *
 * Remove this class when https://github.com/doctrine/dbal/pull/7659 is released.
 */
final class Connection extends \Doctrine\DBAL\Connection
{
    public function beginTransaction(): void
    {
        try {
            parent::beginTransaction();
        } catch (Exception $e) {
            if (1 === $this->getTransactionNestingLevel()) {
                $this->close();
            }
            throw $e;
        }
    }
}
