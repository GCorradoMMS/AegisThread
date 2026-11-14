<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

use AegisThread\Domain\Ingestion\Document;
use AegisThread\Domain\Ingestion\DocumentContentRepository;
use AegisThread\Domain\Ingestion\DocumentRepository;
use AegisThread\Domain\Ingestion\DocumentStatus;
use AegisThread\Domain\Ingestion\IngestionDomainException;
use AegisThread\Domain\Tenant\TenantId;
use AegisThread\Domain\Tenant\TenantRepository;

/**
 * Use case: rebuild derived artifacts (R17 — the demonstrated rebuild
 * path for every derived artifact type: extracted text and chunk
 * embeddings).
 *
 * Scope: --document=<id> rebuilds that document (resolved per tenant,
 * scoped lookups); --all rebuilds every COMPLETED document across all
 * tenants, each resolved and processed within its own tenant scope
 * (ADR-0010: no unscoped storage API exists).
 *
 * The wipe (extracted text + chunk set) happens inside the pipeline's
 * single final transaction; the deterministic chunker and deterministic
 * adapter make the rebuilt state equivalent (R9 properties carry over).
 */
final class RebuildDocumentArtifacts
{
    public function __construct(
        private readonly TenantRepository $tenants,
        private readonly DocumentRepository $documents,
        private readonly DocumentContentRepository $content,
        private readonly ArtifactPipeline $pipeline,
    ) {
    }

    /**
     * @return list<RebuildOutcome> one entry per rebuilt document
     */
    public function __invoke(?string $documentId): array
    {
        $outcomes = [];

        foreach ($this->tenants->allIds() as $tenantId) {
            foreach ($this->candidates($tenantId, $documentId) as $document) {
                $outcomes[] = $this->rebuildOne($tenantId, $document);
            }
        }

        return $outcomes;
    }

    /**
     * @return list<Document> completed documents in scope, metadata-only
     */
    private function candidates(TenantId $tenantId, ?string $documentId): array
    {
        if (null !== $documentId) {
            $document = $this->documents->findById($tenantId, $documentId);

            return null !== $document && DocumentStatus::Completed === $document->status() ? [$document] : [];
        }

        $candidates = [];

        foreach ($this->documents->findAllSummariesInTenant($tenantId) as $summary) {
            if (DocumentStatus::Completed !== $summary->status) {
                continue;
            }

            $document = $this->documents->findById($tenantId, $summary->documentId);

            if (null !== $document) {
                $candidates[] = $document;
            }
        }

        return $candidates;
    }

    private function rebuildOne(TenantId $tenantId, Document $document): RebuildOutcome
    {
        // Per-document containment: one failing document must not abort
        // the remaining rebuilds with a raw stack trace — it becomes its
        // own failure outcome (reason code only, NF3-safe) and the run
        // continues; the command exits non-zero if any failed.
        try {
            $loaded = $this->content->load($tenantId, $document->id());

            if (null === $loaded) {
                return new RebuildOutcome($document->id(), null, RebuildOutcome::RESULT_CONTENT_ABSENT);
            }

            $extractedText = $this->pipeline->run($tenantId, $document->id(), $loaded, $document->contentType());

            return new RebuildOutcome($document->id(), \mb_strlen($extractedText), RebuildOutcome::RESULT_REBUILT);
        } catch (IngestionDomainException $terminal) {
            return new RebuildOutcome(
                $document->id(),
                null,
                RebuildOutcome::RESULT_FAILED.':'.$terminal->reasonCode()->value,
            );
        } catch (\Throwable) {
            // A non-domain (infrastructure) fault is contained the same
            // way; the label carries no exception message content (NF3).
            return new RebuildOutcome($document->id(), null, RebuildOutcome::RESULT_FAILED);
        }
    }
}
