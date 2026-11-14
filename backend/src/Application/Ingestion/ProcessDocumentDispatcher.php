<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

use AegisThread\Application\Ingestion\Message\ProcessDocumentMessage;

/**
 * Enqueues a processing task. The implementation (Messenger over the
 * PostgreSQL Doctrine transport) inserts the queue row on the same
 * connection as the surrounding transaction, so enqueueing INSIDE
 * TransactionBoundary::execute is atomic with the document insert (R6,
 * ADR-0011).
 */
interface ProcessDocumentDispatcher
{
    public function dispatch(ProcessDocumentMessage $message): void;
}
