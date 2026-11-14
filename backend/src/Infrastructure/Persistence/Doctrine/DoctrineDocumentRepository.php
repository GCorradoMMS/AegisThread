<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Persistence\Doctrine;

use AegisThread\Domain\Ingestion\Document;
use AegisThread\Domain\Ingestion\DocumentRepository;
use AegisThread\Domain\Ingestion\DocumentStatus;
use AegisThread\Domain\Ingestion\DocumentSummary;
use AegisThread\Domain\Ingestion\IngestionReasonCode;
use AegisThread\Domain\Tenant\TenantId;
use Doctrine\DBAL\Connection;

/**
 * DBAL adapter for the DocumentRepository port (R12).
 *
 * Raw SQL on purpose: the composite primary key (id, tenant_id), the
 * UNIQUE(id) schema belt, and the BYTEA source content make this table a
 * poor ORM entity fit — the aggregate is reconstructed explicitly, with
 * metadata-only reads that never hydrate source content (the port contract)
 * and single-statement state transitions.
 *
 * Every statement is tenant-scoped by its REQUIRED TenantId parameter —
 * no method admits an unscoped query (ADR-0010).
 */
final class DoctrineDocumentRepository implements DocumentRepository
{
    /** Columns of the metadata projection — source_content deliberately absent. */
    private const METADATA_COLUMNS = 'id, tenant_id, owner_user_id, filename, content_type,'
        .' size_bytes, status, reason_code, extracted_text, created_at, updated_at';

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function add(Document $document): void
    {
        $this->connection->executeStatement(
            'INSERT INTO documents (id, tenant_id, owner_user_id, filename, content_type,'
            .' size_bytes, status, reason_code, extracted_text, source_content, created_at, updated_at)'
            .' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, decode(?, \'base64\'), ?, ?)',
            [
                $document->id(),
                $document->tenantId(),
                $document->ownerUserId(),
                $document->filename(),
                $document->contentType(),
                $document->sizeBytes(),
                $document->status()->value,
                $document->reasonCode()?->value,
                $document->extractedText(),
                // BYTEA binding, server-side decode: pdo_pgsql transmits
                // parameters as C strings, so binding the bytes directly
                // would truncate at the first NUL byte and let PostgreSQL
                // parse the value in bytea ESCAPE format (a backslash in
                // the content corrupts it or fails the insert outright).
                // base64 transport + decode() carries the EXACT bytes (R4)
                // — verified 2026-11-08 against pdo_pgsql/PostgreSQL 18.
                \base64_encode($document->sourceContent()),
                self::instant($document->createdAt()),
                self::instant($document->updatedAt()),
            ],
        );
    }

    public function findById(TenantId $tenantId, string $documentId): ?Document
    {
        $row = $this->connection->fetchAssociative(
            'SELECT '.self::METADATA_COLUMNS.' FROM documents WHERE tenant_id = ? AND id = ?',
            [$tenantId->value(), $documentId],
        );

        return \is_array($row) ? $this->hydrateMetadataOnly($row) : null;
    }

    public function findSummariesForOwner(TenantId $tenantId, string $ownerUserId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::METADATA_COLUMNS.' FROM documents'
            .' WHERE tenant_id = ? AND owner_user_id = ? ORDER BY created_at DESC, id',
            [$tenantId->value(), $ownerUserId],
        );

        return \array_map($this->hydrateSummary(...), $rows);
    }

    public function findAllSummariesInTenant(TenantId $tenantId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::METADATA_COLUMNS.' FROM documents WHERE tenant_id = ? ORDER BY created_at, id',
            [$tenantId->value()],
        );

        return \array_map($this->hydrateSummary(...), $rows);
    }

    public function updateStatus(
        TenantId $tenantId,
        string $documentId,
        DocumentStatus $status,
        ?IngestionReasonCode $reasonCode,
        ?string $extractedText,
        \DateTimeImmutable $updatedAt,
    ): void {
        $this->connection->executeStatement(
            'UPDATE documents SET status = ?, reason_code = ?, extracted_text = ?, updated_at = ?'
            .' WHERE tenant_id = ? AND id = ?',
            [
                $status->value,
                $reasonCode?->value,
                $extractedText,
                self::instant($updatedAt),
                $tenantId->value(),
                $documentId,
            ],
        );
    }

    public function remove(TenantId $tenantId, string $documentId): void
    {
        $this->connection->executeStatement(
            'DELETE FROM documents WHERE tenant_id = ? AND id = ?',
            [$tenantId->value(), $documentId],
        );
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function hydrateMetadataOnly(array $row): Document
    {
        return Document::restoreWithoutContent(
            id: self::str($row['id']),
            tenantId: self::str($row['tenant_id']),
            ownerUserId: self::str($row['owner_user_id']),
            filename: self::str($row['filename']),
            contentType: self::str($row['content_type']),
            sizeBytes: self::int($row['size_bytes']),
            status: DocumentStatus::from(self::str($row['status'])),
            reasonCode: self::hydrateReasonCode($row['reason_code'] ?? null),
            extractedText: null === $row['extracted_text'] ? null : self::str($row['extracted_text']),
            createdAt: self::hydrateInstant(self::str($row['created_at'])),
            updatedAt: self::hydrateInstant(self::str($row['updated_at'])),
        );
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function hydrateSummary(array $row): DocumentSummary
    {
        return new DocumentSummary(
            documentId: self::str($row['id']),
            tenantId: self::str($row['tenant_id']),
            ownerUserId: self::str($row['owner_user_id']),
            filename: self::str($row['filename']),
            contentType: self::str($row['content_type']),
            sizeBytes: self::int($row['size_bytes']),
            status: DocumentStatus::from(self::str($row['status'])),
            reasonCode: self::hydrateReasonCode($row['reason_code'] ?? null),
            createdAt: self::hydrateInstant(self::str($row['created_at'])),
            updatedAt: self::hydrateInstant(self::str($row['updated_at'])),
        );
    }

    private static function hydrateReasonCode(mixed $value): ?IngestionReasonCode
    {
        return null === $value ? null : IngestionReasonCode::from(self::str($value));
    }

    /**
     * TIMESTAMPTZ values arrive as PostgreSQL text instants, which
     * DateTimeImmutable parses (including the "+00" UTC offset form).
     */
    private static function hydrateInstant(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value);
    }

    /**
     * TIMESTAMPTZ binding for raw SQL: PostgreSQL accepts ISO text with an
     * explicit UTC offset (microseconds included). Binding the
     * DateTimeImmutable object itself would leave PDO converting the
     * object to string, which it cannot — a raw parameter error, not a
     * defined failure.
     */
    private static function instant(\DateTimeImmutable $value): string
    {
        return $value->format('Y-m-d H:i:s.uO');
    }

    // Row-value coercion: database rows are array<string, mixed>; every
    // column is narrowed explicitly — malformed data fails loudly instead
    // of silently casting.

    private static function str(mixed $value): string
    {
        \assert(\is_string($value));

        return $value;
    }

    private static function int(mixed $value): int
    {
        \assert(\is_int($value));

        return $value;
    }
}
