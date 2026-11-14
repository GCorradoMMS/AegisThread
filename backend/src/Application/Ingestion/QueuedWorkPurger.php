<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

use AegisThread\Domain\Tenant\TenantId;

/**
 * Purges queued and failed work for a document (R11 delete-wins):
 * removing the document must leave no replayable task behind.
 */
interface QueuedWorkPurger
{
    public function purgeForDocument(TenantId $tenantId, string $documentId): void;
}
