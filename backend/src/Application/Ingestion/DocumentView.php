<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * GET /api/documents/{id} body allowlist. Reason codes surface here
 * (R5 visibility, NF4). No source content, no extracted text.
 */
final readonly class DocumentView implements \JsonSerializable
{
    public function __construct(
        public readonly string $documentId,
        public readonly string $filename,
        public readonly string $contentType,
        public readonly int $sizeBytes,
        public readonly string $status,
        public readonly ?string $reasonCode,
        public readonly \DateTimeImmutable $createdAt,
        public readonly \DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * @return array{documentId: string, filename: string, contentType: string, sizeBytes: int, status: string, reasonCode: string|null, createdAt: string, updatedAt: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'documentId' => $this->documentId,
            'filename' => $this->filename,
            'contentType' => $this->contentType,
            'sizeBytes' => $this->sizeBytes,
            'status' => $this->status,
            'reasonCode' => $this->reasonCode,
            'createdAt' => $this->createdAt->format(\DATE_RFC3339),
            'updatedAt' => $this->updatedAt->format(\DATE_RFC3339),
        ];
    }
}
