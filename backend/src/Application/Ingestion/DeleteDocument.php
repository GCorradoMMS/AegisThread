<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

use AegisThread\Domain\Ingestion\DocumentRepository;
use AegisThread\Domain\Tenant\TenantId;

/**
 * Use case: delete a document (R11 delete-wins, R15 cascade).
 *
 * ONE transaction: the document row goes (chunks cascade at the database
 * level) and queued+failed task rows are purged — no replayable work may
 * outlive the document. A task already in a worker's hand finds no
 * document within tenant scope and acknowledges without effects.
 */
final class DeleteDocument
{
    public function __construct(
        private readonly DocumentAccessGuard $access,
        private readonly TransactionBoundary $transaction,
        private readonly QueuedWorkPurger $purger,
        private readonly DocumentRepository $documents,
    ) {
    }

    public function __invoke(?Actor $actor, string $documentId): void
    {
        $document = $this->access->accessibleDocument($actor, $documentId, 'document.delete');

        // Unreachable with a null actor: accessibleDocument records the
        // denial and throws before returning. Narrowed for the closure.
        \assert($actor instanceof Actor);

        $this->transaction->execute(function () use ($actor, $document): void {
            $this->documents->remove(new TenantId($actor->tenantId), $document->id());
            $this->purger->purgeForDocument(new TenantId($actor->tenantId), $document->id());
        });
    }
}
