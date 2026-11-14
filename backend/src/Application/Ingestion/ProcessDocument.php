<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

use AegisThread\Application\Ingestion\Message\ProcessDocumentMessage;
use AegisThread\Domain\Ingestion\DocumentContentRepository;
use AegisThread\Domain\Ingestion\DocumentRepository;
use AegisThread\Domain\Ingestion\DocumentStatus;
use AegisThread\Domain\Ingestion\IngestionDomainException;
use AegisThread\Domain\Ingestion\IngestionReasonCode;
use AegisThread\Domain\Tenant\TenantId;

/**
 * Use case (worker side): process one queued ingestion task.
 *
 * Semantics (R9, R11, R5):
 * - absent document (deleted between enqueue and delivery) → no-op
 *   acknowledgment — delete-wins;
 * - completed or failed document → no-op — redelivery never duplicates or
 *   resurrects;
 * - pending/processing → mark processing, run the pipeline; terminal
 *   domain failures — including an unreadable schema dimension, which
 *   fails safe as DIMENSION_MISMATCH (R18) — are persisted (status=failed
 *   + reason code, one transaction) and re-signalled as
 *   TerminalProcessingFailure so the transport retries and finally files
 *   the task in the failure transport; transient failures propagate
 *   untouched (plain retry).
 */
final class ProcessDocument
{
    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly DocumentContentRepository $content,
        private readonly ArtifactPipeline $pipeline,
    ) {
    }

    public function __invoke(ProcessDocumentMessage $message): ProcessDocumentOutcome
    {
        $tenantId = new TenantId($message->tenantId);

        $document = $this->documents->findById($tenantId, $message->documentId);

        if (null === $document) {
            return ProcessDocumentOutcome::skippedAbsent();
        }

        if (DocumentStatus::Completed === $document->status() || DocumentStatus::Failed === $document->status()) {
            return ProcessDocumentOutcome::skippedTerminal();
        }

        $content = $this->content->load($tenantId, $message->documentId);

        if (null === $content) {
            return ProcessDocumentOutcome::skippedAbsent();
        }

        $this->documents->updateStatus(
            $tenantId,
            $message->documentId,
            DocumentStatus::Processing,
            null,
            null,
            new \DateTimeImmutable(),
        );

        try {
            $this->pipeline->run($tenantId, $message->documentId, $content, $document->contentType());
        } catch (IngestionDomainException $terminal) {
            // One transaction: status=failed + machine-readable reason (R5).
            $this->documents->updateStatus(
                $tenantId,
                $message->documentId,
                DocumentStatus::Failed,
                $terminal->reasonCode(),
                null,
                new \DateTimeImmutable(),
            );

            // Re-signal: the transport retries, then files the task in the
            // failure transport (R8). Subsequent redeliveries no-op on the
            // failed state above.
            throw new TerminalProcessingFailure($terminal->reasonCode());
        } catch (EmbeddingSchemaUnknownException $unreadable) {
            // R18 fail-safe: a dimension the schema does not disclose is a
            // dimension that cannot be validated — treated as the terminal
            // DIMENSION_MISMATCH failure (the pipeline wrote nothing).
            $this->documents->updateStatus(
                $tenantId,
                $message->documentId,
                DocumentStatus::Failed,
                IngestionReasonCode::DimensionMismatch,
                null,
                new \DateTimeImmutable(),
            );

            throw new TerminalProcessingFailure(IngestionReasonCode::DimensionMismatch);
        }

        return ProcessDocumentOutcome::processed();
    }
}
