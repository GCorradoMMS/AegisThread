<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

use AegisThread\Domain\Ingestion\DocumentRepository;
use AegisThread\Domain\Ingestion\DocumentSummary;
use AegisThread\Domain\Tenant\TenantId;

/**
 * Use case: list the actor's own documents within the actor's tenant
 * (user-only visibility, R13).
 */
final class ListOwnedDocuments
{
    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly DocumentAccessGuard $access,
    ) {
    }

    /**
     * @return list<DocumentSummary>
     */
    public function __invoke(?Actor $actor): array
    {
        $resolved = $this->access->requireActor($actor, 'document.list');

        return $this->documents->findSummariesForOwner(
            new TenantId($resolved->tenantId),
            $resolved->userId,
        );
    }
}
