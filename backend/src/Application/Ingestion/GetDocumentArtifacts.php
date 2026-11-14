<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

use AegisThread\Domain\Ingestion\DocumentChunkRepository;
use AegisThread\Domain\Tenant\TenantId;

/**
 * Use case: observe one document's derived artifacts (R4, R17).
 */
final class GetDocumentArtifacts
{
    public function __construct(
        private readonly DocumentAccessGuard $access,
        private readonly DocumentChunkRepository $chunks,
    ) {
    }

    public function __invoke(?Actor $actor, string $documentId): DocumentArtifactView
    {
        $document = $this->access->accessibleDocument($actor, $documentId, 'document.artifacts');

        // Unreachable with a null actor: accessibleDocument records the
        // denial and throws before returning. Narrowed for the scope below.
        \assert($actor instanceof Actor);

        $tenantId = new TenantId($actor->tenantId);
        $chunkViews = [];
        foreach ($this->chunks->findByDocument($tenantId, $documentId) as $chunk) {
            $chunkViews[] = new ChunkArtifactView(
                position: $chunk->position(),
                text: $chunk->text(),
                embeddingDimensions: $chunk->embedding()?->dimension(),
            );
        }

        return new DocumentArtifactView(
            documentId: $document->id(),
            extractedText: $document->extractedText(),
            chunks: $chunkViews,
        );
    }
}
