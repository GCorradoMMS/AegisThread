<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support\Fakes;

use AegisThread\Domain\Ingestion\Document;
use AegisThread\Domain\Ingestion\DocumentRepository;
use AegisThread\Domain\Ingestion\DocumentStatus;
use AegisThread\Domain\Ingestion\DocumentSummary;
use AegisThread\Domain\Ingestion\IngestionReasonCode;
use AegisThread\Domain\Tenant\TenantId;

/**
 * In-memory DocumentRepository double with the port's tenant-scoping
 * contract: every lookup keys on tenant, so cross-tenant queries return
 * nothing exactly like the real adapter must.
 */
final class FakeDocumentRepository implements DocumentRepository
{
    /** @var array<string, Document> keyed "<tenantId>|<documentId>" */
    public array $documents = [];

    /** @var list<array{tenantId: string, documentId: string, status: DocumentStatus, reasonCode: IngestionReasonCode|null, extractedText: string|null, updatedAt: \DateTimeImmutable}> */
    public array $statusWrites = [];

    /** @var list<array{tenantId: string, documentId: string}> */
    public array $removals = [];

    /** @var list<array{tenantId: string, documentId: string}> every findById call, for no-lookup assertions */
    public array $findByIdCalls = [];

    public function add(Document $document): void
    {
        $this->documents[$this->key(new TenantId($document->tenantId()), $document->id())] = $document;
    }

    public function findById(TenantId $tenantId, string $documentId): ?Document
    {
        $this->findByIdCalls[] = ['tenantId' => $tenantId->value(), 'documentId' => $documentId];

        return $this->documents[$this->key($tenantId, $documentId)] ?? null;
    }

    public function findSummariesForOwner(TenantId $tenantId, string $ownerUserId): array
    {
        return \array_values(\array_filter(
            $this->summaries($tenantId),
            static fn (DocumentSummary $summary): bool => $summary->ownerUserId === $ownerUserId,
        ));
    }

    public function findAllSummariesInTenant(TenantId $tenantId): array
    {
        return $this->summaries($tenantId);
    }

    public function updateStatus(
        TenantId $tenantId,
        string $documentId,
        DocumentStatus $status,
        ?IngestionReasonCode $reasonCode,
        ?string $extractedText,
        \DateTimeImmutable $updatedAt,
    ): void {
        $this->statusWrites[] = [
            'tenantId' => $tenantId->value(),
            'documentId' => $documentId,
            'status' => $status,
            'reasonCode' => $reasonCode,
            'extractedText' => $extractedText,
            'updatedAt' => $updatedAt,
        ];

        $document = $this->documents[$this->key($tenantId, $documentId)] ?? null;

        if (null !== $document) {
            if (DocumentStatus::Failed === $status) {
                $document->fail($reasonCode ?? IngestionReasonCode::EmptyDocument, $updatedAt);
            } elseif (DocumentStatus::Completed === $status) {
                $document->complete($extractedText ?? '', $updatedAt);
            } elseif (DocumentStatus::Processing === $status) {
                $document->markProcessing($updatedAt);
            }
        }
    }

    public function remove(TenantId $tenantId, string $documentId): void
    {
        $this->removals[] = ['tenantId' => $tenantId->value(), 'documentId' => $documentId];
        unset($this->documents[$this->key($tenantId, $documentId)]);
    }

    private function key(TenantId $tenantId, string $documentId): string
    {
        return $tenantId->value().'|'.$documentId;
    }

    /**
     * @return list<DocumentSummary>
     */
    private function summaries(TenantId $tenantId): array
    {
        $summaries = [];

        foreach ($this->documents as $document) {
            if ($document->tenantId() !== $tenantId->value()) {
                continue;
            }

            $summaries[] = new DocumentSummary(
                documentId: $document->id(),
                tenantId: $document->tenantId(),
                ownerUserId: $document->ownerUserId(),
                filename: $document->filename(),
                contentType: $document->contentType(),
                sizeBytes: $document->sizeBytes(),
                status: $document->status(),
                reasonCode: $document->reasonCode(),
                createdAt: $document->createdAt(),
                updatedAt: $document->updatedAt(),
            );
        }

        return $summaries;
    }
}
