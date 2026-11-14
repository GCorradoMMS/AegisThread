<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Persistence\Doctrine;

use AegisThread\Domain\Ingestion\DocumentChunk;
use AegisThread\Domain\Ingestion\DocumentChunkRepository;
use AegisThread\Domain\Tenant\TenantId;
use AegisThread\Infrastructure\Persistence\Doctrine\Type\VectorType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Type as DbalType;

/**
 * DBAL adapter for the DocumentChunkRepository port (R12).
 *
 * replaceForDocument is the idempotent write behind processing AND rebuild
 * (R9, R17): delete + insert, run inside the pipeline's single final
 * transaction. The composite foreign key (document_id, tenant_id) →
 * documents with ON DELETE CASCADE makes a chunk referencing a foreign-
 * tenant document unrepresentable at the database level, and deletions
 * cascade without application code (R15).
 *
 * Every statement is tenant-scoped by its REQUIRED TenantId parameter.
 */
final class DoctrineDocumentChunkRepository implements DocumentChunkRepository
{
    private const VECTOR_TYPE_NAME = VectorType::NAME;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function replaceForDocument(TenantId $tenantId, string $documentId, array $chunks): void
    {
        if (!DbalType::hasType(self::VECTOR_TYPE_NAME)) {
            DbalType::addType(self::VECTOR_TYPE_NAME, VectorType::class);
        }

        $this->connection->executeStatement(
            'DELETE FROM document_chunks WHERE tenant_id = ? AND document_id = ?',
            [$tenantId->value(), $documentId],
        );

        foreach ($chunks as $chunk) {
            $this->connection->insert(
                'document_chunks',
                [
                    'id' => $chunk->id(),
                    'tenant_id' => $chunk->tenantId(),
                    'document_id' => $chunk->documentId(),
                    'position' => $chunk->position(),
                    'text' => $chunk->text(),
                    'embedding' => $chunk->embedding(),
                ],
                [
                    'id' => 'guid',
                    'tenant_id' => 'guid',
                    'document_id' => 'guid',
                    'position' => ParameterType::INTEGER,
                    'text' => ParameterType::STRING,
                    'embedding' => self::VECTOR_TYPE_NAME,
                ],
            );
        }
    }

    public function findByDocument(TenantId $tenantId, string $documentId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, tenant_id, document_id, position, text, embedding::text AS embedding'
            .' FROM document_chunks WHERE tenant_id = ? AND document_id = ? ORDER BY position',
            [$tenantId->value(), $documentId],
        );

        return \array_map(static fn (array $row): DocumentChunk => new DocumentChunk(
            id: self::str($row['id']),
            tenantId: self::str($row['tenant_id']),
            documentId: self::str($row['document_id']),
            position: self::int($row['position']),
            text: self::str($row['text']),
            embedding: null === $row['embedding']
                ? null
                : VectorType::parseLiteral(self::str($row['embedding'])),
        ), $rows);
    }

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
