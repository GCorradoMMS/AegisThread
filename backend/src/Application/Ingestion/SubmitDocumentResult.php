<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * Outcome of SubmitDocument: the 202 body's allowlist
 * ({documentId, status}) — nothing else is emitted.
 */
final readonly class SubmitDocumentResult implements \JsonSerializable
{
    public function __construct(
        public readonly string $documentId,
        public readonly string $status,
    ) {
    }

    /**
     * @return array{documentId: string, status: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'documentId' => $this->documentId,
            'status' => $this->status,
        ];
    }
}
