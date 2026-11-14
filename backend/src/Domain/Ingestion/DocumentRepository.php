<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

use AegisThread\Domain\Tenant\TenantId;

/**
 * Persistence port for Document aggregates (ADR-0010, R12: every method
 * takes the TenantId — no storage API admits an unscoped query).
 */
interface DocumentRepository
{
    /**
     * Inserts the document INCLUDING its source content (the row is the
     * source of truth, R4).
     */
    public function add(Document $document): void;

    /**
     * Metadata-only lookup (no source-content hydration).
     */
    public function findById(TenantId $tenantId, string $documentId): ?Document;

    /**
     * @return list<DocumentSummary> all documents owned by the user within
     *                               the tenant
     */
    public function findSummariesForOwner(TenantId $tenantId, string $ownerUserId): array;

    /**
     * @return list<DocumentSummary> ALL documents within the tenant — the
     *                               operator-level sweep used by the
     *                               rebuild path (R17); still
     *                               tenant-scoped by its required
     *                               TenantId (ADR-0010)
     */
    public function findAllSummariesInTenant(TenantId $tenantId): array;

    /**
     * State transition write (no content rewrite). Writes status, reason
     * code, extracted text, and the updated-at stamp in one statement.
     */
    public function updateStatus(
        TenantId $tenantId,
        string $documentId,
        DocumentStatus $status,
        ?IngestionReasonCode $reasonCode,
        ?string $extractedText,
        \DateTimeImmutable $updatedAt,
    ): void;

    /**
     * Deletes the document row; derived artifacts cascade at the database
     * level (R15).
     */
    public function remove(TenantId $tenantId, string $documentId): void;
}
