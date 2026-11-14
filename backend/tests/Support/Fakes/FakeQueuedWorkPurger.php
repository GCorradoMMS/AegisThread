<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support\Fakes;

use AegisThread\Application\Ingestion\QueuedWorkPurger;
use AegisThread\Domain\Tenant\TenantId;

final class FakeQueuedWorkPurger implements QueuedWorkPurger
{
    /** @var list<array{tenantId: string, documentId: string}> */
    public array $purgings = [];

    public function purgeForDocument(TenantId $tenantId, string $documentId): void
    {
        $this->purgings[] = ['tenantId' => $tenantId->value(), 'documentId' => $documentId];
    }
}
