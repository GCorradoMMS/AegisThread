<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

/**
 * A metadata-only document projection for list paths: no source content,
 * no extracted text.
 */
final readonly class DocumentSummary implements \JsonSerializable
{
    public function __construct(
        public readonly string $documentId,
        public readonly string $tenantId,
        public readonly string $ownerUserId,
        public readonly string $filename,
        public readonly string $contentType,
        public readonly int $sizeBytes,
        public readonly DocumentStatus $status,
        public readonly ?IngestionReasonCode $reasonCode,
        public readonly \DateTimeImmutable $createdAt,
        public readonly \DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * The list-route body allowlist: identifiers and state only — no
     * source content, no extracted text (NF3, R4); no tenant/owner
     * references (the list is exclusively the actor's own, R13).
     *
     * @return array{documentId: string, filename: string, contentType: string, sizeBytes: int, status: string, reasonCode: string|null, createdAt: string, updatedAt: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'documentId' => $this->documentId,
            'filename' => $this->filename,
            'contentType' => $this->contentType,
            'sizeBytes' => $this->sizeBytes,
            'status' => $this->status->value,
            'reasonCode' => $this->reasonCode?->value,
            'createdAt' => $this->createdAt->format(\DATE_RFC3339),
            'updatedAt' => $this->updatedAt->format(\DATE_RFC3339),
        ];
    }
}
