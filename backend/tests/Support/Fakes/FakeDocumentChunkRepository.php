<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support\Fakes;

use AegisThread\Domain\Ingestion\DocumentChunk;
use AegisThread\Domain\Ingestion\DocumentChunkRepository;
use AegisThread\Domain\Tenant\TenantId;

final class FakeDocumentChunkRepository implements DocumentChunkRepository
{
    /** @var array<string, list<DocumentChunk>> keyed "<tenantId>|<documentId>" */
    public array $chunks = [];

    public int $replacements = 0;

    public function replaceForDocument(TenantId $tenantId, string $documentId, array $chunks): void
    {
        ++$this->replacements;
        $this->chunks[$tenantId->value().'|'.$documentId] = $chunks;
    }

    public function findByDocument(TenantId $tenantId, string $documentId): array
    {
        return $this->chunks[$tenantId->value().'|'.$documentId] ?? [];
    }
}
