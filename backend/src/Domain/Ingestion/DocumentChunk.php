<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

/**
 * A derived chunk artifact: a text slice of the document's extracted text
 * with its embedding (ADR-0002: derived, rebuildable, never authoritative).
 */
final readonly class DocumentChunk
{
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $documentId,
        private int $position,
        private string $text,
        private ?EmbeddingVector $embedding,
    ) {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function tenantId(): string
    {
        return $this->tenantId;
    }

    public function documentId(): string
    {
        return $this->documentId;
    }

    public function position(): int
    {
        return $this->position;
    }

    public function text(): string
    {
        return $this->text;
    }

    public function embedding(): ?EmbeddingVector
    {
        return $this->embedding;
    }
}
