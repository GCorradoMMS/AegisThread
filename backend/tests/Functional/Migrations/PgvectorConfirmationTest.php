<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Migrations;

use AegisThread\Tests\Support\DatabaseMigrations;
use AegisThread\Tests\Support\RawSchemaFixtures;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * R19: the M2 evidence confirming pgvector's vector-capability flip from
 * Proposed to Confirmed (ADR-0002). Three facts, all checked against the
 * live database:
 *
 *  1. the embedding column carries a typmod dimension (vector(1536)) —
 *     mixed-width vectors are unrepresentable, the fail-safe of ADR-0012;
 *  2. an HNSW index with the vector_cosine_ops operator class exists;
 *  3. cosine-distance search over real vector rows returns the
 *     mathematically nearest neighbor.
 */
#[Group('requires-db')]
final class PgvectorConfirmationTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();

        $connection = self::getContainer()->get('doctrine')->getConnection();
        \assert($connection instanceof Connection);
        $this->connection = $connection;

        DatabaseMigrations::assertDatabaseExists($this->connection);

        $migrate = DatabaseMigrations::migrate();
        self::assertSame(0, $migrate->exitCode, $migrate->output);
    }

    public function testEmbeddingColumnCarriesTheConfiguredDimensionTypmod(): void
    {
        $typmod = $this->connection->fetchOne(
            "SELECT a.atttypmod FROM pg_attribute a
             WHERE a.attrelid = 'document_chunks'::regclass AND a.attname = 'embedding'",
        );

        self::assertIsNumeric($typmod, 'The embedding column must exist on document_chunks.');
        self::assertSame(1536, (int) $typmod, 'The embedding column dimension typmod must be the deployment default.');
    }

    public function testHnswIndexWithCosineOpsExists(): void
    {
        $row = $this->connection->fetchAssociative(
            "SELECT i.relname AS index_name, op.opcname AS opclass
             FROM pg_index x
             JOIN pg_class c ON c.oid = x.indrelid
             JOIN pg_class i ON i.oid = x.indexrelid
             JOIN pg_am am ON am.oid = i.relam
             JOIN pg_opclass op ON op.oid = x.indclass[0]
             WHERE c.relname = 'document_chunks' AND am.amname = 'hnsw'",
        );

        self::assertNotFalse($row, 'An HNSW index on document_chunks must exist.');
        self::assertSame('vector_cosine_ops', $row['opclass'], 'The HNSW index must use cosine distance ops.');
    }

    public function testCosineDistanceSearchReturnsTheNearestNeighbor(): void
    {
        $tenantId = '55555555-5555-4555-8555-555555555555';
        $userId = '66666666-6666-4666-8666-666666666666';
        $documentId = '77777777-7777-4777-8777-777777777777';

        // 1536-wide vectors: the first three coordinates carry the
        // direction, the rest are zeros (the column is vector(1536)).
        $north = $this->literal1536([1, 0, 0]);
        $east = $this->literal1536([0, 1, 0]);
        $diagonal = $this->literal1536([0.7071, 0.7071, 0]);

        $this->connection->executeStatement('DELETE FROM document_chunks');
        $this->connection->executeStatement('DELETE FROM documents');
        RawSchemaFixtures::seedTenant($this->connection, $tenantId, 'pgvector-confirmation');
        RawSchemaFixtures::seedUser($this->connection, $userId, $tenantId);
        RawSchemaFixtures::seedDocumentWithChunks(
            $this->connection,
            $documentId,
            $tenantId,
            $userId,
            'probe content',
            [
                ['position' => 0, 'text' => 'north-pointing', 'embedding' => $north],
                ['position' => 1, 'text' => 'east-pointing', 'embedding' => $east],
                ['position' => 2, 'text' => 'diagonal', 'embedding' => $diagonal],
            ],
        );

        // Cosine distance (<=>): the nearest neighbor of the query vector.
        $nearest = $this->connection->fetchOne(
            'SELECT text FROM document_chunks WHERE document_id = ? ORDER BY embedding <=> ?::vector LIMIT 1',
            [$documentId, $this->literal1536([0.99, 0.1, 0])],
        );

        self::assertSame('north-pointing', $nearest, 'Cosine search must return the mathematically nearest vector.');

        // The dimension constraint is enforced by the type: a 2-wide vector
        // must be rejected (fail-safe, ADR-0012).
        $rejected = false;
        try {
            $this->connection->executeStatement(
                'INSERT INTO document_chunks (id, tenant_id, document_id, position, text, embedding)'
                ." VALUES ('88888888-8888-4888-8888-888888888888', ?, ?, 9, 'wrong width', '[1,0]'::vector)",
                [$tenantId, $documentId],
            );
        } catch (\Doctrine\DBAL\Exception $e) {
            $rejected = true;
        }

        self::assertTrue($rejected, 'A wrong-width vector must be rejected by the vector(1536) column type.');
    }

    /**
     * Builds a vector(1536) text literal from the given leading values.
     *
     * @param list<float|int> $leading
     */
    private function literal1536(array $leading): string
    {
        return '['.\implode(',', [...$leading, ...\array_fill(0, 1536 - \count($leading), 0)]).']';
    }
}
