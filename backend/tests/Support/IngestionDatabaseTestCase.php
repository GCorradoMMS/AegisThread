<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;

/**
 * Shared plumbing for the requires-db ingestion suites: a migrated,
 * clean-slate test database and the assertion helpers every suite needs.
 *
 * Clean slate per suite: all ingestion data and queue rows are deleted in
 * setUp — the suites run serially against one scratch database
 * (<db>_test), never against the dev database.
 */
abstract class IngestionDatabaseTestCase extends KernelTestCase
{
    protected Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();

        $connection = self::getContainer()->get('doctrine')->getConnection();
        \assert($connection instanceof Connection);
        $this->connection = $connection;

        DatabaseMigrations::assertDatabaseExists($this->connection);
        self::ensureMigrated();

        // Clean slate: FK-ordered purge of ingestion data, identity rows
        // and queue rows (serial suite runs) — robust to accumulated rows
        // from prior failed runs.
        RawSchemaFixtures::purgeApplicationData($this->connection);
    }

    protected function seedActor(string $tenantId, string $userId, string $suffix): void
    {
        // Seed the tenant row only when ABSENT: seedTenant's robust
        // cleanup deletes the tenant's users, so a second seedTenant call
        // for the SAME tenant would destroy actors an earlier seedActor
        // call just created (multi-actor suites seed one tenant several
        // times). The per-test purge in setUp guarantees the clean slate;
        // this guard only avoids re-running the destructive re-seed.
        $tenantExists = $this->connection->fetchOne('SELECT COUNT(*) FROM tenants WHERE id = ?', [$tenantId]);
        \assert(\is_numeric($tenantExists));

        if (0 === (int) $tenantExists) {
            RawSchemaFixtures::seedTenant($this->connection, $tenantId, 'tenant-'.$suffix);
        }

        RawSchemaFixtures::seedUser($this->connection, $userId, $tenantId, $suffix.'-user@example.com');
    }

    /**
     * @param array<int<0, max>|string, mixed> $params
     */
    protected function scalarInt(string $sql, array $params = []): int
    {
        $value = $this->connection->fetchOne($sql, $params);
        \assert(\is_numeric($value));

        return (int) $value;
    }

    protected function ingestionQueueCount(): int
    {
        return $this->scalarInt(
            "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'ingestion'",
        );
    }

    protected function failedQueueCount(): int
    {
        return $this->scalarInt(
            "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'failed'",
        );
    }

    protected function chunkCountFor(string $documentId): int
    {
        return $this->scalarInt(
            'SELECT COUNT(*) FROM document_chunks WHERE document_id = ?',
            [$documentId],
        );
    }

    /**
     * Seeds a raw document row without going through the application (the
     * "data that already exists" shape used to force worker-side paths no
     * submission flow can produce).
     *
     * @param list<array{position: int, text: string, embedding: string}> $chunks
     */
    protected function seedRawDocument(
        string $documentId,
        string $tenantId,
        string $ownerUserId,
        string $content,
        string $contentType = 'text/plain',
        string $status = 'pending',
        ?string $reasonCode = null,
        array $chunks = [],
    ): void {
        RawSchemaFixtures::seedDocumentWithChunks(
            $this->connection,
            $documentId,
            $tenantId,
            $ownerUserId,
            $content,
            $chunks,
        );

        // Adjust the columns RawSchemaFixtures pins (status/content type).
        $this->connection->executeStatement(
            'UPDATE documents SET content_type = ?, status = ?, reason_code = ?, extracted_text = NULL WHERE id = ?',
            [$contentType, $status, $reasonCode, $documentId],
        );
    }

    /**
     * Seeds a queue row directly — used to exercise purge/queue states a
     * serial test run cannot race into.
     */
    protected function seedQueueRow(string $queueName, string $body): int
    {
        $this->connection->executeStatement(
            'INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at)'
            ." VALUES (?, '[]', ?, now(), now())",
            [$body, $queueName],
        );

        return $this->scalarInt('SELECT MAX(id) FROM messenger_messages');
    }

    /**
     * Seeds a queue row in the REAL transport shape: the Doctrine
     * transport's PhpSerializer stores addslashes(serialize(Envelope)) —
     * an ESCAPED ENVELOPE carrying the message, not a bare message (the
     * reviewer-verified vendor behavior; the purger decodes this shape).
     */
    protected function seedTransportRow(string $queueName, object $message): int
    {
        return $this->seedQueueRow(
            $queueName,
            \addslashes(\serialize(new Envelope($message))),
        );
    }

    /**
     * The migration state is whatever the previous suite left behind;
     * migrate() is a no-op when everything is applied and repairs a
     * downgraded schema otherwise.
     */
    private static function ensureMigrated(): void
    {
        $result = DatabaseMigrations::migrate();
        \assert(0 === $result->exitCode, "migrations must be applicable:\n".$result->output);
    }
}
