<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Migrations;

use AegisThread\Tests\Support\ConsoleResult;
use AegisThread\Tests\Support\DatabaseMigrations;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Full migration lifecycle against the live PostgreSQL database
 * (group requires-db; excluded from the default suite).
 *
 * Verifies the M2 schema contract end to end (supersedes the M1 contract —
 * reviewed contract change): pgvector enabled; exactly ONE vector column
 * (document_chunks.embedding); users gained tenant_id; the tenants,
 * documents, document_chunks, access_denials, and messenger_messages
 * tables exist with all seven migrations applied — plus reversibility,
 * re-apply idempotence, and the no-op second run.
 *
 * Fixture state: the suffixed test database (<db>_test, see
 * DatabaseMigrations::assertDatabaseExists) must exist; this test manages
 * all schema itself (down to 0 → up → no-op → down → up).
 */
#[Group('requires-db')]
final class MigrationRoundTripTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();

        // ConnectionRegistry::getConnection() is typed object (storage
        // agnostic); the assert narrows to the DBAL connection.
        $connection = self::getContainer()->get('doctrine')->getConnection();
        \assert($connection instanceof Connection);
        $this->connection = $connection;

        DatabaseMigrations::assertDatabaseExists($this->connection);
    }

    public function testFullMigrationLifecycle(): void
    {
        // Start from a known-clean state: everything down.
        $reset = DatabaseMigrations::migrate('first');
        $this->assertMigrateSucceeded($reset);

        // Up: all seven migrations apply.
        $up = DatabaseMigrations::migrate();
        $this->assertMigrateSucceeded($up);
        foreach ($this->expectedVersions() as $version) {
            self::assertStringContainsString($version, $up->output);
        }

        $this->assertPgvectorEnabled();
        $this->assertVectorColumns(['document_chunks.embedding']);
        $this->assertUsersColumns(['created_at', 'email', 'id', 'tenant_id']);
        $this->assertTablesExist([
            'tenants',
            'users',
            'documents',
            'document_chunks',
            'access_denials',
            'messenger_messages',
        ]);
        $this->assertAppliedVersions($this->expectedVersions());

        // A second run right after up is a no-op.
        $noop = DatabaseMigrations::migrate();
        $this->assertMigrateSucceeded($noop);
        self::assertStringContainsString('Already at the latest version', $noop->output);

        // Down to version 0: extension and every M1/M2 table are gone.
        $down = DatabaseMigrations::migrate('first');
        $this->assertMigrateSucceeded($down);

        self::assertFalse(
            $this->connection->fetchOne(
                "SELECT extversion FROM pg_extension WHERE extname = 'vector'",
            ),
            'The vector extension must be gone after down().',
        );
        foreach (['tenants', 'users', 'documents', 'document_chunks', 'access_denials', 'messenger_messages'] as $table) {
            self::assertNull(
                $this->connection->fetchOne(\sprintf('SELECT to_regclass(%s)', $this->connection->quote($table))),
                \sprintf('The %s table must be gone after down().', $table),
            );
        }
        $this->assertAppliedVersions([]);

        // Up again: idempotent re-apply from a fully migrated-down state.
        $reup = DatabaseMigrations::migrate();
        $this->assertMigrateSucceeded($reup);

        $this->assertPgvectorEnabled();
        $this->assertVectorColumns(['document_chunks.embedding']);
        $this->assertUsersColumns(['created_at', 'email', 'id', 'tenant_id']);
        $this->assertTablesExist(['tenants', 'documents', 'document_chunks', 'access_denials', 'messenger_messages']);
    }

    /**
     * @return list<string> sorted applied version class names
     */
    private function expectedVersions(): array
    {
        return [
            'DoctrineMigrations\Version20261025000001',
            'DoctrineMigrations\Version20261025000002',
            'DoctrineMigrations\Version20261101000001',
            'DoctrineMigrations\Version20261101000002',
            'DoctrineMigrations\Version20261101000003',
            'DoctrineMigrations\Version20261101000004',
            'DoctrineMigrations\Version20261101000005',
        ];
    }

    private function assertMigrateSucceeded(ConsoleResult $result): void
    {
        self::assertSame(0, $result->exitCode, "Migration command failed:\n{$result->output}");
    }

    /**
     * @param list<string> $expected sorted applied version names
     */
    private function assertAppliedVersions(array $expected): void
    {
        $versions = $this->connection->fetchFirstColumn(
            'SELECT version FROM doctrine_migration_versions ORDER BY version',
        );

        self::assertSame($expected, $versions, 'The migration metadata table must reflect the applied versions exactly.');
    }

    private function assertPgvectorEnabled(): void
    {
        $version = $this->connection->fetchOne(
            'SELECT extversion FROM pg_extension WHERE extname = \'vector\'',
        );

        self::assertIsString($version, 'The vector extension must be listed in pg_extension.');
        self::assertNotSame('', $version);
    }

    /**
     * The M2 schema contract: exactly these vector columns, qualified as
     * <table>.<column> (the M1 contract of ZERO vector columns ended with
     * the reviewed M2 migration set).
     *
     * @param list<string> $expected sorted qualified column names
     */
    private function assertVectorColumns(array $expected): void
    {
        $columns = $this->connection->fetchFirstColumn(
            "SELECT table_name || '.' || column_name"
            .' FROM information_schema.columns WHERE udt_name = \'vector\''
            .' ORDER BY table_name, column_name',
        );

        self::assertSame($expected, $columns, 'The vector-column contract must match exactly.');
    }

    /**
     * @param list<string> $tables
     */
    private function assertTablesExist(array $tables): void
    {
        foreach ($tables as $table) {
            self::assertNotNull(
                $this->connection->fetchOne(\sprintf('SELECT to_regclass(%s)', $this->connection->quote($table))),
                \sprintf('The %s table must exist after up().', $table),
            );
        }
    }

    /**
     * @param list<string> $expected sorted column names
     */
    private function assertUsersColumns(array $expected): void
    {
        $columns = $this->connection->fetchFirstColumn(
            'SELECT column_name FROM information_schema.columns'
            ." WHERE table_name = 'users' ORDER BY column_name",
        );

        self::assertSame($expected, $columns, 'users must have exactly the approved columns.');
    }
}
