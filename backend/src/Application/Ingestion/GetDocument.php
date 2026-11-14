<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * Use case: observe one document's ingestion state (NF4 per-document
 * status, R5 visible reason codes).
 */
final class GetDocument
{
    public function __construct(
        private readonly DocumentAccessGuard $access,
    ) {
    }

    public function __invoke(?Actor $actor, string $documentId): DocumentView
    {
        $document = $this->access->accessibleDocument($actor, $documentId, 'document.read');

        return new DocumentView(
            documentId: $document->id(),
            filename: $document->filename(),
            contentType: $document->contentType(),
            sizeBytes: $document->sizeBytes(),
            status: $document->status()->value,
            reasonCode: $document->reasonCode()?->value,
            createdAt: $document->createdAt(),
            updatedAt: $document->updatedAt(),
        );
    }
}
