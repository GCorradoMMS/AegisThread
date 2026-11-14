<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * GET /api/documents/{id}/artifacts body allowlist: the derived artifacts
 * (extracted text, chunks) that are rebuildable and never authoritative
 * (R4, R17).
 */
final readonly class DocumentArtifactView implements \JsonSerializable
{
    /**
     * @param list<ChunkArtifactView> $chunks
     */
    public function __construct(
        public readonly string $documentId,
        public readonly ?string $extractedText,
        public readonly array $chunks,
    ) {
    }

    /**
     * @return array{documentId: string, extractedText: string|null, chunks: list<ChunkArtifactView>}
     */
    public function jsonSerialize(): array
    {
        return [
            'documentId' => $this->documentId,
            'extractedText' => $this->extractedText,
            'chunks' => $this->chunks,
        ];
    }
}
