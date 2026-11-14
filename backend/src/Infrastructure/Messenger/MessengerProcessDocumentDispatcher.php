<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Messenger;

use AegisThread\Application\Ingestion\Message\ProcessDocumentMessage;
use AegisThread\Application\Ingestion\ProcessDocumentDispatcher;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Messenger adapter for the ProcessDocumentDispatcher port.
 *
 * The bus routes ProcessDocumentMessage to the async_ingestion transport
 * (config/packages/messenger.yaml), whose Doctrine transport inserts the
 * queue row on the SAME DBAL connection the submitting transaction holds —
 * dispatching INSIDE TransactionBoundary::execute therefore commits (or
 * rolls back) atomically with the document row (R6, ADR-0011; verified
 * against the installed symfony/doctrine-messenger vendor code,
 * 2026-11-01).
 */
final class MessengerProcessDocumentDispatcher implements ProcessDocumentDispatcher
{
    public function __construct(
        private readonly MessageBusInterface $bus,
    ) {
    }

    public function dispatch(ProcessDocumentMessage $message): void
    {
        $this->bus->dispatch($message);
    }
}
