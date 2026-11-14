<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support\Fakes;

use AegisThread\Application\Ingestion\TransactionBoundary;

/**
 * Runs the work closure immediately (the Doctrine adapter commits on
 * success); records executions and rollbacks for atomicity assertions.
 */
final class FakeTransactionBoundary implements TransactionBoundary
{
    public int $executions = 0;

    public int $rollbacks = 0;

    /** @var list<\Closure> */
    public array $workLog = [];

    public function execute(\Closure $work): mixed
    {
        ++$this->executions;
        $this->workLog[] = $work;

        try {
            return $work();
        } catch (\Throwable $e) {
            ++$this->rollbacks;

            throw $e;
        }
    }
}
