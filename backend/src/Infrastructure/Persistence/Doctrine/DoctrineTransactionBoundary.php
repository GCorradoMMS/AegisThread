<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Persistence\Doctrine;

use AegisThread\Application\Ingestion\TransactionBoundary;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Doctrine adapter for the TransactionBoundary port: one unit of work on
 * the ORM's underlying DBAL connection — commit on success, rollback on
 * any throwable, rethrow the original cause.
 *
 * Explicit begin/commit/rollback on the connection (not
 * EntityManager::wrapInTransaction) on purpose: wrapInTransaction also
 * flushes the UnitOfWork and closes the entity manager on failure —
 * behavior this boundary must NOT impose on callers that never touch the
 * UnitOfWork (the ingestion repositories are raw-SQL adapters).
 *
 * Atomic enqueue (R6, ADR-0011) rides on this: the Messenger Doctrine
 * transport resolves `doctrine://default` to the SAME DBAL connection, and
 * its send-path INSERT executes inside whatever transaction is active —
 * so a dispatch inside execute() commits (or rolls back) atomically with
 * the other statements of the closure. Verified 2026-11-01 against the
 * installed symfony/doctrine-messenger 8.1.10 vendor code.
 */
final class DoctrineTransactionBoundary implements TransactionBoundary
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function execute(\Closure $work): mixed
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $result = $work();

            $connection->commit();

            return $result;
        } catch (\Throwable $failure) {
            $connection->rollBack();

            throw $failure;
        }
    }
}
