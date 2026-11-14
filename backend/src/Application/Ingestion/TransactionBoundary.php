<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * Transaction boundary port: the application describes ONE unit of work;
 * the infrastructure adapter (Doctrine) commits on success and rolls back
 * on any throwable.
 *
 * This is the port behind atomic enqueue (R6, ADR-0011) and the single
 * final store transaction of the pipeline.
 */
interface TransactionBoundary
{
    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public function execute(\Closure $work): mixed;
}
