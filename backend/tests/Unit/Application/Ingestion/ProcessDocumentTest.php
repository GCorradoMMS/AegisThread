<?php

declare(strict_types=1);

namespace AegisThread\Tests\Unit\Application\Ingestion;

use AegisThread\Application\Ingestion\ArtifactPipeline;
use AegisThread\Application\Ingestion\Message\ProcessDocumentMessage;
use AegisThread\Application\Ingestion\ProcessDocument;
use AegisThread\Application\Ingestion\ProcessDocumentOutcome;
use AegisThread\Application\Ingestion\TerminalProcessingFailure;
use AegisThread\Domain\Ingestion\Document;
use AegisThread\Domain\Ingestion\DocumentStatus;
use AegisThread\Domain\Ingestion\IngestionReasonCode;
use AegisThread\Domain\Ingestion\PlainTextDocumentParser;
use AegisThread\Tests\Support\Fakes\ConfigurableEmbeddingGateway;
use AegisThread\Tests\Support\Fakes\FakeDocumentChunkRepository;
use AegisThread\Tests\Support\Fakes\FakeDocumentContentRepository;
use AegisThread\Tests\Support\Fakes\FakeDocumentRepository;
use AegisThread\Tests\Support\Fakes\FakeIngestionSettings;
use AegisThread\Tests\Support\Fakes\FakeTransactionBoundary;
use AegisThread\Tests\Support\Fakes\SequentialIdGenerator;
use AegisThread\Tests\Support\Fakes\StubEmbeddingSchemaReader;
use PHPUnit\Framework\TestCase;

/**
 * Worker-side semantics: delete-wins no-ops, redelivery no-ops, terminal
 * persistence + re-signal, and the dimension fail-safe writing nothing.
 */
final class ProcessDocumentTest extends TestCase
{
    private FakeDocumentRepository $documents;

    private FakeDocumentContentRepository $content;

    private FakeDocumentChunkRepository $chunks;

    private ConfigurableEmbeddingGateway $gateway;

    protected function setUp(): void
    {
        $this->documents = new FakeDocumentRepository();
        $this->content = new FakeDocumentContentRepository();
        $this->chunks = new FakeDocumentChunkRepository();
        $this->gateway = new ConfigurableEmbeddingGateway();
    }

    public function testAbsentDocumentIsANoOpAcknowledgment(): void
    {
        $outcome = $this->process(new ProcessDocumentMessage('missing', 'tenant-1', 'user-1'));

        self::assertSame('skipped_absent', $outcome->outcome);
        self::assertSame([], $this->documents->statusWrites, 'Absent documents write nothing (delete-wins).');
        self::assertSame(0, $this->chunks->replacements);
    }

    public function testCompletedDocumentRedeliveryIsANoOp(): void
    {
        $document = $this->seedDocument(status: DocumentStatus::Completed);
        $this->content->contents['tenant-1|'.$document->id()] = 'irrelevant';
        $chunksBefore = $this->chunks->replacements;

        $outcome = $this->process($this->message($document->id()));

        self::assertSame('skipped_terminal', $outcome->outcome);
        self::assertSame($chunksBefore, $this->chunks->replacements, 'Redelivery never duplicates artifacts (R9).');
    }

    public function testFailedDocumentRedeliveryIsANoOp(): void
    {
        $document = $this->seedDocument(status: DocumentStatus::Failed, reasonCode: IngestionReasonCode::EmptyDocument);

        $outcome = $this->process($this->message($document->id()));

        self::assertSame('skipped_terminal', $outcome->outcome);
    }

    public function testEmptyContentFailsTerminallyWithEmptyDocumentReason(): void
    {
        $document = $this->seedDocument(status: DocumentStatus::Pending);
        $this->content->contents['tenant-1|'.$document->id()] = '';

        try {
            $this->process($this->message($document->id()));
            self::fail('Expected TerminalProcessingFailure.');
        } catch (TerminalProcessingFailure $e) {
            self::assertStringContainsString('EMPTY_DOCUMENT', $e->getMessage());
            self::assertStringNotContainsString($document->id().':content', $e->getMessage());
        }

        $this->assertTerminalWrite($document->id(), IngestionReasonCode::EmptyDocument);
    }

    public function testMalformedContentFailsTerminallyWithMalformedReason(): void
    {
        $document = $this->seedDocument(status: DocumentStatus::Pending);
        $this->content->contents['tenant-1|'.$document->id()] = "\xff\xfe garbage";

        try {
            $this->process($this->message($document->id()));
            self::fail('Expected TerminalProcessingFailure.');
        } catch (TerminalProcessingFailure) {
        }

        $this->assertTerminalWrite($document->id(), IngestionReasonCode::MalformedDocument);
        self::assertSame(0, $this->chunks->replacements, 'Terminal failures write no artifacts.');
    }

    public function testDimensionMismatchFailsSafeWritingNothing(): void
    {
        $document = $this->seedDocument(status: DocumentStatus::Pending);
        $this->content->contents['tenant-1|'.$document->id()] = 'legit text';
        $this->gateway->dimension = 1024;

        try {
            $this->process($this->message($document->id()));
            self::fail('Expected TerminalProcessingFailure.');
        } catch (TerminalProcessingFailure $e) {
            self::assertStringContainsString('DIMENSION_MISMATCH', $e->getMessage());
        }

        $this->assertTerminalWrite($document->id(), IngestionReasonCode::DimensionMismatch);
        self::assertSame(0, $this->chunks->replacements, 'R18: a dimension mismatch must write NOTHING.');
    }

    public function testUnknownSchemaDimensionFailsSafeWritingNothing(): void
    {
        $document = $this->seedDocument(status: DocumentStatus::Pending);
        $this->content->contents['tenant-1|'.$document->id()] = 'legit text';

        $pipeline = $this->pipeline(schemaReader: new StubEmbeddingSchemaReader(
            throwable: new \AegisThread\Application\Ingestion\EmbeddingSchemaUnknownException('migrations pending'),
        ));
        $process = new ProcessDocument($this->documents, $this->content, $pipeline);

        try {
            ($process)($this->message($document->id()));
            self::fail('Expected TerminalProcessingFailure.');
        } catch (TerminalProcessingFailure $e) {
            self::assertStringContainsString('DIMENSION_MISMATCH', $e->getMessage());
        }

        $this->assertTerminalWrite($document->id(), IngestionReasonCode::DimensionMismatch);
        self::assertSame(0, $this->chunks->replacements);
    }

    public function testSuccessfulRunStoresArtifactsAndCompletedStatus(): void
    {
        $document = $this->seedDocument(status: DocumentStatus::Pending);
        $this->content->contents['tenant-1|'.$document->id()] = 'first chunk text. second chunk text.';

        $outcome = $this->process($this->message($document->id()));

        self::assertTrue($outcome->isProcessed());
        self::assertSame(1, $this->chunks->replacements);
        self::assertCount(1, $this->chunks->chunks['tenant-1|'.$document->id()]);
        $chunk = $this->chunks->chunks['tenant-1|'.$document->id()][0];
        self::assertSame(0, $chunk->position());
        self::assertSame(1536, $chunk->embedding()?->dimension());

        $writes = $this->documents->statusWrites;
        $lastWrite = \end($writes);
        \assert(\is_array($lastWrite));
        self::assertSame(DocumentStatus::Completed, $lastWrite['status']);
        self::assertNull($lastWrite['reasonCode']);
        self::assertSame('first chunk text. second chunk text.', $lastWrite['extractedText']);
    }

    public function testTransientPipelineFailurePropagatesWithoutTerminalWrite(): void
    {
        $document = $this->seedDocument(status: DocumentStatus::Pending);
        $this->content->contents['tenant-1|'.$document->id()] = 'legit text';
        $this->gateway->throwable = new \RuntimeException('adapter transport down');

        try {
            $this->process($this->message($document->id()));
            self::fail('Expected the transient failure to propagate.');
        } catch (\RuntimeException $e) {
            self::assertSame('adapter transport down', $e->getMessage());
        }

        $terminalWrites = \array_filter(
            $this->documents->statusWrites,
            static fn (array $write): bool => DocumentStatus::Failed === $write['status'],
        );
        self::assertSame([], $terminalWrites, 'Transient failures are NOT terminal: plain retry.');
    }

    private function process(ProcessDocumentMessage $message): ProcessDocumentOutcome
    {
        $process = new ProcessDocument($this->documents, $this->content, $this->pipeline());

        return ($process)($message);
    }

    private function pipeline(?StubEmbeddingSchemaReader $schemaReader = null): ArtifactPipeline
    {
        return new ArtifactPipeline(
            parser: new PlainTextDocumentParser(),
            chunker: new \AegisThread\Domain\Ingestion\DeterministicChunker(),
            embeddings: $this->gateway,
            settings: new FakeIngestionSettings(embeddingDimension: 1536),
            schemaReader: $schemaReader ?? new StubEmbeddingSchemaReader(1536),
            transaction: new FakeTransactionBoundary(),
            documents: $this->documents,
            chunks: $this->chunks,
            ids: new SequentialIdGenerator(),
        );
    }

    private function seedDocument(
        DocumentStatus $status = DocumentStatus::Pending,
        ?IngestionReasonCode $reasonCode = null,
    ): Document {
        $document = new Document(
            id: (new SequentialIdGenerator())->generate(),
            tenantId: 'tenant-1',
            ownerUserId: 'user-1',
            filename: 'a.txt',
            contentType: 'text/plain',
            sourceContent: '',
            status: $status,
            reasonCode: $reasonCode,
        );
        $this->documents->add($document);

        return $document;
    }

    private function message(string $documentId): ProcessDocumentMessage
    {
        return new ProcessDocumentMessage($documentId, 'tenant-1', 'user-1');
    }

    private function assertTerminalWrite(string $documentId, IngestionReasonCode $reasonCode): void
    {
        $terminalWrites = \array_values(\array_filter(
            $this->documents->statusWrites,
            static fn (array $write): bool => DocumentStatus::Failed === $write['status'],
        ));

        self::assertCount(1, $terminalWrites, 'Exactly one terminal write.');
        self::assertSame($documentId, $terminalWrites[0]['documentId']);
        self::assertSame($reasonCode, $terminalWrites[0]['reasonCode'], 'The machine-readable reason code must be persisted (R5).');
    }
}
