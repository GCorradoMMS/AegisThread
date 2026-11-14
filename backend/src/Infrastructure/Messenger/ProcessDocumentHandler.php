<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Messenger;

use AegisThread\Application\Ingestion\Message\ProcessDocumentMessage;
use AegisThread\Application\Ingestion\ProcessDocument;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Transport adapter: one queued ingestion task → the ProcessDocument use
 * case. Thin by design — no pipeline logic here.
 *
 * Outcome mapping (R9, R11, R5, R8):
 * - processed / skipped (absent or terminal) → return: the task is
 *   acknowledged, redelivery never duplicates or resurrects;
 * - terminal domain failure → TerminalProcessingFailure propagates:
 *   the transport retries it with the configured backoff and finally
 *   files it in the failure transport (operator visibility, no silent
 *   drop);
 * - transient failures propagate untouched → plain retry.
 *
 * Log lines carry identifiers and outcome labels only — never content
 * (NF3).
 */
#[AsMessageHandler]
final class ProcessDocumentHandler
{
    public function __construct(
        private readonly ProcessDocument $processDocument,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(ProcessDocumentMessage $message): void
    {
        $outcome = ($this->processDocument)($message);

        $this->logger->info('ingestion task {outcome}: document={documentId} tenant={tenantId}', [
            'outcome' => $outcome->outcome,
            'reasonCode' => $outcome->reasonCode?->value,
            'documentId' => $message->documentId,
            'tenantId' => $message->tenantId,
        ]);
    }
}
