<?php

declare(strict_types=1);

namespace AegisThread\Tests\Unit\Application\Ingestion;

use AegisThread\Application\Ingestion\ArtifactPipeline;
use AegisThread\Application\Ingestion\RebuildDocumentArtifacts;
use AegisThread\Domain\Ai\EmbeddingResult;
use AegisThread\Domain\Ingestion\DeterministicChunker;
use AegisThread\Domain\Ingestion\Document;
use AegisThread\Domain\Ingestion\DocumentStatus;
use AegisThread\Domain\Ingestion\IngestionReasonCode;
use AegisThread\Domain\Ingestion\PlainTextDocumentParser;
use AegisThread\Domain\Tenant\Tenant;
use AegisThread\Tests\Support\Fakes\FakeDocumentChunkRepository;
use AegisThread\Tests\Support\Fakes\FakeDocumentContentRepository;
use AegisThread\Tests\Support\Fakes\FakeDocumentRepository;
use AegisThread\Tests\Support\Fakes\FakeEmbeddingGateway;
use AegisThread\Tests\Support\Fakes\FakeIngestionSettings;
use AegisThread\Tests\Support\Fakes\FakeTenantRepository;
use AegisThread\Tests\Support\Fakes\FakeTransactionBoundary;
use AegisThread\Tests\Support\Fakes\SequentialIdGenerator;
use AegisThread\Tests\Support\Fakes\StubEmbeddingSchemaReader;
use PHPUnit\Framework\TestCase;

/**
 * Rebuild SCOPE selection (R17) with fakes only: --all covers exactly the
 * COMPLETED documents of every tenant (pending/failed are out of scope —
 * the rebuild path never touches non-terminal state), --document covers
 * exactly that one document when completed, and an unknown id yields no
 * outcomes.
 *
 * The pipeline is the REAL ArtifactPipeline over fakes, so in-scope
 * documents produce genuine 'rebuilt' outcomes.
 */
final class RebuildDocumentArtifactsTest extends TestCase
{
    private const TENANT_1 = 'da100000-0000-4000-8000-000000000001';

    private const TENANT_2 = 'da200000-0000-4000-8000-000000000001';

    private FakeDocumentRepository $documents;

    private FakeDocumentContentRepository $content;

    private RebuildDocumentArtifacts $rebuild;

    protected function setUp(): void
    {
        $this->documents = new FakeDocumentRepository();
        $this->content = new FakeDocumentContentRepository();

        $tenants = new FakeTenantRepository();
        $tenants->add(new Tenant(self::TENANT_1, 'tenant-1'));
        $tenants->add(new Tenant(self::TENANT_2, 'tenant-2'));

        $this->seed(self::TENANT_1, 'doc-completed-1', DocumentStatus::Completed);
        $this->seed(self::TENANT_1, 'doc-pending-1', DocumentStatus::Pending);
        $this->seed(self::TENANT_1, 'doc-failed-1', DocumentStatus::Failed);
        $this->seed(self::TENANT_2, 'doc-completed-2', DocumentStatus::Completed);

        $this->rebuild = new RebuildDocumentArtifacts(
            $tenants,
            $this->documents,
            $this->content,
            $this->pipeline(),
        );
    }

    public function testAllScopeCoversExactlyTheCompletedDocumentsOfEveryTenant(): void
    {
        $outcomes = ($this->rebuild)(null);

        self::assertSame(
            ['doc-completed-1', 'doc-completed-2'],
            $this->outcomeDocumentIds($outcomes),
            '--all must rebuild exactly the COMPLETED documents of every tenant '
            .'(pending and failed documents are out of scope).',
        );

        foreach ($outcomes as $outcome) {
            self::assertSame('rebuilt', $outcome->result);
            self::assertSame(11, $outcome->extractedTextLength, 'The extracted text length is observable, never content.');
        }
    }

    public function testDocumentScopeCoversExactlyTheNamedCompletedDocument(): void
    {
        $outcomes = ($this->rebuild)('doc-completed-2');

        self::assertSame(['doc-completed-2'], $this->outcomeDocumentIds($outcomes));
    }

    public function testUnknownDocumentIdYieldsNoOutcomes(): void
    {
        self::assertSame([], ($this->rebuild)('doc-absent'));
    }

    public function testNonCompletedDocumentIsOutOfScopeInDocumentMode(): void
    {
        self::assertSame([], ($this->rebuild)('doc-pending-1'), 'A pending document must not be rebuilt.');
        self::assertSame([], ($this->rebuild)('doc-failed-1'), 'A failed document must not be rebuilt.');
    }

    /**
     * @param list<\AegisThread\Application\Ingestion\RebuildOutcome> $outcomes
     *
     * @return list<string> sorted document ids
     */
    private function outcomeDocumentIds(array $outcomes): array
    {
        $ids = \array_map(static fn ($o): string => $o->documentId, $outcomes);
        \sort($ids);

        return $ids;
    }

    private function seed(string $tenantId, string $documentId, DocumentStatus $status): void
    {
        $document = new Document(
            id: $documentId,
            tenantId: $tenantId,
            ownerUserId: 'owner-1',
            filename: 'doc.txt',
            contentType: 'text/plain',
            sourceContent: '',
        );

        // The constructor stamps pending; the non-pending states are the
        // domain state transitions.
        if (DocumentStatus::Completed === $status) {
            $document->complete('rebuildable', new \DateTimeImmutable());
        } elseif (DocumentStatus::Failed === $status) {
            $document->fail(IngestionReasonCode::EmptyDocument, new \DateTimeImmutable());
        }

        $this->documents->add($document);
        $this->content->contents[$tenantId.'|'.$documentId] = 'rebuildable';
    }

    /**
     * The REAL pipeline over fakes: a completed in-scope document produces
     * a genuine 'rebuilt' outcome (11-char extracted text).
     */
    private function pipeline(): ArtifactPipeline
    {
        return new ArtifactPipeline(
            new PlainTextDocumentParser(),
            new DeterministicChunker(),
            new FakeEmbeddingGateway(new EmbeddingResult(\array_fill(0, 8, 0.5))),
            new FakeIngestionSettings(embeddingDimension: 8),
            new StubEmbeddingSchemaReader(8),
            new FakeTransactionBoundary(),
            $this->documents,
            new FakeDocumentChunkRepository(),
            new SequentialIdGenerator(),
        );
    }
}
