<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Ingestion;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\SubmitDocument;
use AegisThread\Domain\Ingestion\DocumentChunk;
use AegisThread\Domain\Ingestion\DocumentChunkRepository;
use AegisThread\Domain\Ingestion\DocumentContentRepository;
use AegisThread\Domain\Ingestion\DocumentRepository;
use AegisThread\Domain\Ingestion\DocumentStatus;
use AegisThread\Domain\Tenant\TenantId;
use AegisThread\Domain\Tenant\TenantRepository;
use AegisThread\Tests\Support\IngestionDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * R12 row-level tenant scoping at the storage layer: with a FOREIGN
 * tenant scope, every port method finds nothing and changes nothing; the
 * composite foreign keys make a cross-tenant reference unrepresentable at
 * the database level. TenantRepository::allIds() is the sole sanctioned
 * crossing (identities only).
 */
#[Group('requires-db')]
final class TenantScopingTest extends IngestionDatabaseTestCase
{
    private const TENANT_A = 'b1000000-0000-4000-8000-000000000001';

    private const USER_A = 'b1000000-0000-4000-8000-0000000000a1';

    private const TENANT_B = 'b1000000-0000-4000-8000-000000000002';

    private const USER_B = 'b1000000-0000-4000-8000-0000000000b2';

    private function tenantA(): TenantId
    {
        return new TenantId(self::TENANT_A);
    }

    private function tenantB(): TenantId
    {
        return new TenantId(self::TENANT_B);
    }

    public function testEveryPortMethodWithAForeignTenantFindsAndChangesNothing(): void
    {
        $this->seedActor(self::TENANT_A, self::USER_A, 'scope-a');
        $this->seedActor(self::TENANT_B, self::USER_B, 'scope-b');

        $submit = self::getContainer()->get(SubmitDocument::class);
        $result = ($submit)(new Actor(self::USER_A, self::TENANT_A), 'secret.txt', 'text/plain', 'tenant A private content');
        $documentId = $result->documentId;

        $documents = self::getContainer()->get(DocumentRepository::class);
        $chunks = self::getContainer()->get(DocumentChunkRepository::class);
        $content = self::getContainer()->get(DocumentContentRepository::class);

        // Reads with the foreign scope: nothing resolves.
        self::assertNull($documents->findById($this->tenantB(), $documentId), 'Cross-tenant findById must not resolve (R12).');
        self::assertSame([], $documents->findSummariesForOwner($this->tenantB(), self::USER_A));
        self::assertSame([], $documents->findAllSummariesInTenant($this->tenantB()));
        self::assertNull($content->load($this->tenantB(), $documentId), 'Cross-tenant content must not resolve.');
        self::assertSame([], $chunks->findByDocument($this->tenantB(), $documentId));

        // Writes with the foreign scope: no effect.
        $documents->updateStatus(
            $this->tenantB(),
            $documentId,
            DocumentStatus::Failed,
            null,
            null,
            new \DateTimeImmutable(),
        );
        self::assertSame(
            'pending',
            $this->scalarString('SELECT status FROM documents WHERE id = ?', [$documentId]),
            'A foreign-scope status write must not touch the row.',
        );

        $documents->remove($this->tenantB(), $documentId);
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM documents WHERE id = ?', [$documentId]), 'A foreign-scope remove must be a no-op.');

        // The owner still sees everything.
        self::assertNotNull($documents->findById($this->tenantA(), $documentId));
        self::assertSame('tenant A private content', $content->load($this->tenantA(), $documentId));
    }

    public function testCompositeForeignKeyRejectsCrossTenantChunkReferences(): void
    {
        $this->seedActor(self::TENANT_A, self::USER_A, 'fk-a');
        $this->seedActor(self::TENANT_B, self::USER_B, 'fk-b');

        $submit = self::getContainer()->get(SubmitDocument::class);
        $result = ($submit)(new Actor(self::USER_A, self::TENANT_A), 'fk.txt', 'text/plain', 'tenant A content');
        $documentId = $result->documentId;

        $chunks = self::getContainer()->get(DocumentChunkRepository::class);

        $crossTenantChunk = new DocumentChunk(
            id: 'b1f00000-0000-4000-8000-0000000000c1',
            tenantId: self::TENANT_B,
            documentId: $documentId, // document lives in tenant A
            position: 0,
            text: 'cross-tenant reference attempt',
            embedding: null,
        );

        try {
            $chunks->replaceForDocument($this->tenantB(), $documentId, [$crossTenantChunk]);
            self::fail('The composite (document_id, tenant_id) foreign key must reject a cross-tenant chunk.');
        } catch (\Doctrine\DBAL\Exception\ConstraintViolationException) {
            // Expected: unrepresentable at the database level (ADR-0010).
        }

        self::assertSame(0, $this->chunkCountFor($documentId), 'Nothing may have been written.');
    }

    public function testTenantRepositoryIsTheSoleSanctionedCrossingPort(): void
    {
        $this->seedActor(self::TENANT_A, self::USER_A, 'tenants-a');
        $this->seedActor(self::TENANT_B, self::USER_B, 'tenants-b');

        $tenants = self::getContainer()->get(TenantRepository::class);

        $ids = \array_map(
            static fn (TenantId $id): string => $id->value(),
            $tenants->allIds(),
        );

        self::assertContains(self::TENANT_A, $ids);
        self::assertContains(self::TENANT_B, $ids);
    }

    /**
     * @param array<int<0, max>|string, mixed> $params
     */
    private function scalarString(string $sql, array $params = []): string
    {
        $value = $this->connection->fetchOne($sql, $params);
        \assert(\is_string($value));

        return $value;
    }
}
