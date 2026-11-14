<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Ingestion;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\DeleteDocument;
use AegisThread\Tests\Support\IngestionDatabaseTestCase;
use AegisThread\Tests\Support\RawSchemaFixtures;
use PHPUnit\Framework\Attributes\Group;

/**
 * R15 deletion cascade at the DATABASE level: deleting a document removes
 * its derived chunk artifacts without any application code — and the
 * delete is tenant-scoped (a foreign-tenant remove is a no-op).
 */
#[Group('requires-db')]
final class DeletionCascadeTest extends IngestionDatabaseTestCase
{
    private const TENANT = 'a3000000-0000-4000-8000-000000000001';

    private const USER = 'a3000000-0000-4000-8000-0000000000a1';

    public function testDeletingADocumentCascadesItsDerivedChunksInTheDatabase(): void
    {
        $this->seedActor(self::TENANT, self::USER, 'cascade');

        $documentId = 'c3000000-0000-4000-8000-0000000000d1';

        $this->seedRawDocument(
            $documentId,
            self::TENANT,
            self::USER,
            'cascade source content',
            chunks: [
                ['position' => 0, 'text' => 'chunk zero', 'embedding' => $this->literal1536([0.1, 0.2])],
                ['position' => 1, 'text' => 'chunk one', 'embedding' => $this->literal1536([0.3, 0.4])],
            ],
        );

        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM documents WHERE id = ?', [$documentId]));
        self::assertSame(2, $this->chunkCountFor($documentId));

        $delete = self::getContainer()->get(DeleteDocument::class);

        ($delete)(new Actor(self::USER, self::TENANT), $documentId);

        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM documents WHERE id = ?', [$documentId]));
        self::assertSame(
            0,
            $this->chunkCountFor($documentId),
            'The chunks must cascade at the database level (R15) — no application cleanup ran.',
        );
    }

    public function testAForeignTenantRemoveIsAnoOp(): void
    {
        $this->seedActor(self::TENANT, self::USER, 'scoped');

        $documentId = 'c3000000-0000-4000-8000-0000000000d2';

        $this->seedRawDocument($documentId, self::TENANT, self::USER, 'scoped content');

        $repository = self::getContainer()->get(\AegisThread\Domain\Ingestion\DocumentRepository::class);

        $foreignTenant = new \AegisThread\Domain\Tenant\TenantId('b9999999-0000-4000-8000-000000000001');
        RawSchemaFixtures::seedTenant($this->connection, $foreignTenant->value(), 'foreign');

        // The scoped remove cannot touch another tenant's row (R12).
        $repository->remove($foreignTenant, $documentId);

        self::assertSame(
            1,
            $this->scalarInt('SELECT COUNT(*) FROM documents WHERE id = ?', [$documentId]),
            \sprintf('A foreign-tenant remove must be a no-op.'),
        );
    }

    /**
     * Builds a vector(1536) text literal from the given leading values.
     *
     * @param list<float|int> $leading
     */
    private function literal1536(array $leading): string
    {
        $values = [...$leading, ...\array_fill(0, 1536 - \count($leading), 0)];

        return '['.\implode(',', \array_map(static fn (float|int $v): string => (string) $v, $values)).']';
    }
}
