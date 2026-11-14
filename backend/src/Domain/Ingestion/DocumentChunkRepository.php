<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

use AegisThread\Domain\Tenant\TenantId;

/**
 * Persistence port for derived chunk artifacts (R12: tenant-scoped by
 * construction).
 */
interface DocumentChunkRepository
{
    /**
     * Replaces the whole chunk set of one document (delete + insert) —
     * the idempotent write behind processing AND rebuild (R9, R17).
     *
     * @param list<DocumentChunk> $chunks
     */
    public function replaceForDocument(TenantId $tenantId, string $documentId, array $chunks): void;

    /**
     * @return list<DocumentChunk> ordered by position
     */
    public function findByDocument(TenantId $tenantId, string $documentId): array;
}
