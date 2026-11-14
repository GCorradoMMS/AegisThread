<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support\Fakes;

use AegisThread\Application\Ingestion\Message\ProcessDocumentMessage;
use AegisThread\Application\Ingestion\ProcessDocumentDispatcher;

/**
 * Records dispatched messages; optionally fails on dispatch to simulate a
 * transport outage inside the submitting transaction.
 */
final class RecordingProcessDocumentDispatcher implements ProcessDocumentDispatcher
{
    /** @var list<ProcessDocumentMessage> */
    public array $dispatched = [];

    public function __construct(
        private readonly ?\Throwable $throwable = null,
    ) {
    }

    public function dispatch(ProcessDocumentMessage $message): void
    {
        if (null !== $this->throwable) {
            throw $this->throwable;
        }

        $this->dispatched[] = $message;
    }
}
