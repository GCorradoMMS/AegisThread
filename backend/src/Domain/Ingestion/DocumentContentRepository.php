<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

use AegisThread\Domain\Tenant\TenantId;

/**
 * Port for the authoritative document source bytes (R4), kept separate
 * from DocumentRepository so metadata reads never pay the content cost.
 */
interface DocumentContentRepository
{
    /**
     * @return string|null the source bytes, or null when no such document
     *                     exists within the tenant (delete-wins consumers
     *                     treat null as a no-op, R11)
     */
    public function load(TenantId $tenantId, string $documentId): ?string;
}
