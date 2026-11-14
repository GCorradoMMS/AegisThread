<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support;

use Doctrine\DBAL\Connection;

/**
 * Seeds raw rows for requires-db tests that must exercise the schema
 * (reversibility, migration data-bearing down grades) independently of the
 * application layer.
 *
 * Deliberately raw SQL: these fixtures simulate DATA THAT ALREADY EXISTS,
 * which no application flow may construct.
 */
final class RawSchemaFixtures
{
    /** Matches Version20261101000001::DEFAULT_TENANT_ID. */
    public const DEFAULT_TENANT_ID = '00000000-0000-0000-0000-000000000001';

    public static function seedTenant(Connection $connection, string $id = self::DEFAULT_TENANT_ID, string $name = 'default'): void
    {
        // FK order: rows referencing this tenant (denials, chunks,
        // documents, users) go before the tenant itself — robust against
        // rows a prior failed run left behind.
        $connection->executeStatement('DELETE FROM access_denials WHERE tenant_id = ?', [$id]);
        $connection->executeStatement('DELETE FROM document_chunks WHERE tenant_id = ?', [$id]);
        $connection->executeStatement('DELETE FROM documents WHERE tenant_id = ?', [$id]);
        $connection->executeStatement('DELETE FROM users WHERE tenant_id = ?', [$id]);
        $connection->executeStatement('DELETE FROM tenants WHERE id = ?', [$id]);
        $connection->executeStatement(
            'INSERT INTO tenants (id, name, created_at) VALUES (?, ?, now())',
            [$id, $name],
        );
    }

    public static function seedUser(Connection $connection, string $id, string $tenantId = self::DEFAULT_TENANT_ID, string $email = 'seed-user@example.com'): void
    {
        // FK order: this user's documents (and their chunks) plus denial
        // records go before the user itself — robust against accumulated
        // rows from a prior failed run.
        $connection->executeStatement(
            'DELETE FROM document_chunks WHERE document_id IN (SELECT id FROM documents WHERE owner_user_id = ?)',
            [$id],
        );
        $connection->executeStatement('DELETE FROM documents WHERE owner_user_id = ?', [$id]);
        $connection->executeStatement('DELETE FROM access_denials WHERE actor_user_id = ?', [$id]);
        $connection->executeStatement('DELETE FROM users WHERE id = ?', [$id]);
        $connection->executeStatement(
            'INSERT INTO users (id, email, tenant_id, created_at) VALUES (?, ?, ?, now())',
            [$id, $email, $tenantId],
        );
    }

    /**
     * Child-first purge of ALL application data (the clean slate for the
     * requires-db suites): queue rows, denial records, chunks, documents,
     * users, tenants — exactly the order the foreign keys demand, so the
     * result is deterministic regardless of what a prior failed run left
     * behind.
     */
    public static function purgeApplicationData(Connection $connection): void
    {
        $connection->executeStatement('DELETE FROM messenger_messages');
        $connection->executeStatement('DELETE FROM access_denials');
        $connection->executeStatement('DELETE FROM document_chunks');
        $connection->executeStatement('DELETE FROM documents');
        $connection->executeStatement('DELETE FROM users');
        $connection->executeStatement('DELETE FROM tenants');
    }

    /**
     * @param list<array{position: int, text: string, embedding: string}> $chunks
     */
    public static function seedDocumentWithChunks(
        Connection $connection,
        string $documentId,
        string $tenantId,
        string $ownerUserId,
        string $content,
        array $chunks = [],
    ): void {
        $connection->executeStatement('DELETE FROM document_chunks WHERE document_id = ?', [$documentId]);
        $connection->executeStatement('DELETE FROM documents WHERE id = ?', [$documentId]);
        // source_content binds server-side (decode base64): pdo_pgsql
        // parameters are C strings — direct binding would truncate at a
        // NUL byte and mis-parse backslash content in bytea escape format
        // (same mechanism DoctrineDocumentRepository::add handles).
        $connection->executeStatement(
            'INSERT INTO documents (id, tenant_id, owner_user_id, filename, content_type,'
            .' size_bytes, status, reason_code, extracted_text, source_content, created_at, updated_at)'
            ." VALUES (?, ?, ?, 'seed.txt', 'text/plain', ?, 'completed', NULL, ?, decode(?, 'base64'), now(), now())",
            [$documentId, $tenantId, $ownerUserId, \strlen($content), $content, \base64_encode($content)],
        );

        foreach ($chunks as $index => $chunk) {
            $connection->executeStatement(
                'INSERT INTO document_chunks (id, tenant_id, document_id, position, text, embedding)'
                .' VALUES (?, ?, ?, ?, ?, ?::vector)',
                [
                    \sprintf('%08d-0000-0000-0000-000000000000', $index + 1),
                    $tenantId,
                    $documentId,
                    $chunk['position'],
                    $chunk['text'],
                    $chunk['embedding'],
                ],
            );
        }
    }
}
