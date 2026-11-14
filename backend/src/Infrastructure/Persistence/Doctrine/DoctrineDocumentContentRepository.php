<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Persistence\Doctrine;

use AegisThread\Domain\Ingestion\DocumentContentRepository;
use AegisThread\Domain\Tenant\TenantId;
use Doctrine\DBAL\Connection;

/**
 * DBAL adapter for the DocumentContentRepository port (R4: the
 * authoritative source bytes).
 *
 * pdo_pgsql returns BYTEA values as PHP stream resources; the port
 * contract is a string, so resources are read out here. Scoped lookup:
 * a document of another tenant does not resolve (null), delete-wins
 * consumers treat null as a no-op (R11).
 */
final class DoctrineDocumentContentRepository implements DocumentContentRepository
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function load(TenantId $tenantId, string $documentId): ?string
    {
        $value = $this->connection->fetchOne(
            'SELECT source_content FROM documents WHERE tenant_id = ? AND id = ?',
            [$tenantId->value(), $documentId],
        );

        if (false === $value || null === $value) {
            return null;
        }

        if (\is_resource($value)) {
            $contents = \stream_get_contents($value);
            \fclose($value);

            \assert(\is_string($contents));

            return $contents;
        }

        \assert(\is_string($value));

        return $value;
    }
}
