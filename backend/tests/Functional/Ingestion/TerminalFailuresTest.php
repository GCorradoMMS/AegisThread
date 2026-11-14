<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Ingestion;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\Message\ProcessDocumentMessage;
use AegisThread\Application\Ingestion\ProcessDocument;
use AegisThread\Application\Ingestion\SubmissionRejectedException;
use AegisThread\Application\Ingestion\SubmissionRejectionReason;
use AegisThread\Application\Ingestion\SubmitDocument;
use AegisThread\Domain\Ai\EmbeddingGateway;
use AegisThread\Domain\Ingestion\DocumentRepository;
use AegisThread\Domain\Ingestion\IngestionReasonCode;
use AegisThread\Infrastructure\Persistence\Doctrine\DoctrineDocumentRepository;
use AegisThread\Tests\Support\Fakes\ConfigurableEmbeddingGateway;
use AegisThread\Tests\Support\IngestionDatabaseTestCase;
use AegisThread\Tests\Support\InProcessConsole;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;

/**
 * R5 terminal failures, forced per failure class through the real worker
 * use case against the live schema: each terminal class ends at
 * status=failed with its EXACT machine-readable reason code and NO partial
 * state (no chunks, no extracted text). Submission-level rejections
 * (oversize, empty) leave NO row at all.
 *
 * Class → mechanism mapping:
 * - unsupported: a raw-seeded row with a content type no parser accepts
 *   (submission rejects those with 415 — the worker re-checks defensively);
 * - malformed: NUL-byte text (PostgreSQL TEXT cannot store them);
 * - empty (×2): (a) empty body rejected at submission; (b) whitespace-only
 *   body accepted but chunking to zero pieces;
 * - oversize: submission rejected by the operator-configured limit;
 * - embedding: adapter output ≠ configured dimension (container-swapped
 *   adapter, ConfigurableEmbeddingGateway);
 * - storage: a TRANSIENT repository outage propagates untouched — no
 *   failed status, plain retry — and a subsequent delivery completes.
 */
#[Group('requires-db')]
final class TerminalFailuresTest extends IngestionDatabaseTestCase
{
    private const TENANT = 'c2000000-0000-4000-8000-000000000001';

    private const USER = 'c2000000-0000-4000-8000-0000000000a1';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedActor(self::TENANT, self::USER, 'terminal');
    }

    public function testUnsupportedContentTypeIsRejectedAtSubmissionWith415(): void
    {
        $submit = self::getContainer()->get(SubmitDocument::class);

        try {
            ($submit)(new Actor(self::USER, self::TENANT), 'report.pdf', 'application/pdf', 'pdf body');
            self::fail('Expected SubmissionRejectedException.');
        } catch (SubmissionRejectedException $e) {
            self::assertSame(SubmissionRejectionReason::UnsupportedContentType, $e->reason);
        }

        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM documents'), 'A rejected submission leaves no row.');
    }

    public function testOversizeSubmissionIsRejectedWithNoRow(): void
    {
        $booted = InProcessConsole::bootWithEnv(['INGESTION_MAX_DOCUMENT_BYTES' => '1024']);

        try {
            // The RAW kernel container strips private services after
            // compilation — the test service container is the accessor.
            $container = $booted->kernel->getContainer()->get('test.service_container');
            \assert($container instanceof \Symfony\Component\DependencyInjection\ContainerInterface);

            $submit = $container->get(SubmitDocument::class);

            try {
                ($submit)(new Actor(self::USER, self::TENANT), 'big.txt', 'text/plain', \str_repeat('x', 2048));
                self::fail('Expected SubmissionRejectedException.');
            } catch (SubmissionRejectedException $e) {
                self::assertSame(SubmissionRejectionReason::DocumentTooLarge, $e->reason);
            }

            self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM documents'), 'Oversize leaves no row (R1).');
        } finally {
            $booted->shutdown();
        }
    }

    public function testEmptyBodyIsRejectedAtSubmissionWith400(): void
    {
        $submit = self::getContainer()->get(SubmitDocument::class);

        try {
            ($submit)(new Actor(self::USER, self::TENANT), 'empty.txt', 'text/plain', '');
            self::fail('Expected SubmissionRejectedException.');
        } catch (SubmissionRejectedException $e) {
            self::assertSame(SubmissionRejectionReason::EmptyBody, $e->reason);
        }

        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM documents'));
    }

    public function testMalformedContentFailsTerminallyWithExactCodeAndNoPartialState(): void
    {
        $documentId = $this->submitAccepted('malformed.txt', "valid start\x00broken");

        $this->consumeOne();

        $this->assertTerminalState($documentId, IngestionReasonCode::MalformedDocument);
    }

    public function testChunkerEmptyContentFailsTerminallyWithEmptyDocumentCode(): void
    {
        // The second EMPTY_DOCUMENT shape: source content that no
        // submission can create (empty body is rejected at the gate with
        // 400) but which exists as data — zero bytes of text chunk to
        // zero pieces. Raw-seeded + dispatched through the real queue.
        $documentId = 'c2ffe100-0000-4000-8000-0000000000d2';

        $this->seedRawDocument($documentId, self::TENANT, self::USER, '');
        $this->dispatchFor($documentId);

        $this->consumeOne();

        $this->assertTerminalState($documentId, IngestionReasonCode::EmptyDocument);
    }

    public function testWorkerSideUnsupportedContentTypeFailsTerminallyWithExactCode(): void
    {
        // Data that no submission flow can produce (the 415 gate blocks
        // it): a raw row with an unsupported content type. The worker's
        // defensive re-check is the class under test here.
        $documentId = 'c2ffff00-0000-4000-8000-0000000000d1';

        $this->seedRawDocument($documentId, self::TENANT, self::USER, 'binary payload', 'application/octet-stream');
        $this->dispatchFor($documentId);

        $this->consumeOne();

        $this->assertTerminalState($documentId, IngestionReasonCode::UnsupportedContentType);
    }

    /**
     * Enqueues the processing task for a raw-seeded document through the
     * real bus (what the submission transaction would have written).
     */
    private function dispatchFor(string $documentId): void
    {
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);

        $bus->dispatch(new ProcessDocumentMessage($documentId, self::TENANT, self::USER));
    }

    public function testEmbeddingDimensionMismatchFailsTerminallyWithExactCode(): void
    {
        $documentId = $this->submitAccepted('mismatch.txt', 'legit text for the mismatch');

        // Adapter ≠ configuration: swap the container's gateway for one
        // producing a 512-dim vector. The pipeline validates BEFORE any
        // write (R18) and ProcessDocument persists the terminal failure.
        $gateway = new ConfigurableEmbeddingGateway();
        $gateway->dimension = 512;
        self::getContainer()->set(EmbeddingGateway::class, $gateway);

        try {
            $process = self::getContainer()->get(ProcessDocument::class);
            ($process)(new ProcessDocumentMessage($documentId, self::TENANT, self::USER));
            self::fail('Expected TerminalProcessingFailure.');
        } catch (\AegisThread\Application\Ingestion\TerminalProcessingFailure $e) {
            self::assertStringContainsString(IngestionReasonCode::DimensionMismatch->value, $e->getMessage());
        }

        // Drain the submission's queued task through a real worker delivery
        // (fresh kernel, real adapter) — the terminal state no-ops and the
        // task acks (R9) — before asserting the empty queue.
        $this->consumeOne();

        $this->assertTerminalState($documentId, IngestionReasonCode::DimensionMismatch);
    }

    public function testTransientStorageFailurePropagatesWithoutTerminalWriteThenRecovers(): void
    {
        // The repository swap must happen BEFORE any resolution of the
        // DocumentRepository id in this kernel: Symfony's test container
        // refuses to replace an initialized service, and SubmitDocument
        // depends on the repository. The outage wraps a REAL adapter
        // constructed directly over the SAME connection (NOT a container
        // resolution — the test container maps the interface and concrete
        // ids onto ONE service, so resolving the concrete id from inside
        // the decorator would resolve back to the outage itself).
        $container = self::getContainer();
        $outage = new class($this->connection) implements DocumentRepository {
            public function __construct(
                private readonly Connection $connection,
            ) {
            }

            private function inner(): DocumentRepository
            {
                return new DoctrineDocumentRepository($this->connection);
            }

            public function add(\AegisThread\Domain\Ingestion\Document $document): void
            {
                $this->inner()->add($document);
            }

            public function findById(\AegisThread\Domain\Tenant\TenantId $tenantId, string $documentId): ?\AegisThread\Domain\Ingestion\Document
            {
                return $this->inner()->findById($tenantId, $documentId);
            }

            public function findSummariesForOwner(\AegisThread\Domain\Tenant\TenantId $tenantId, string $ownerUserId): array
            {
                return $this->inner()->findSummariesForOwner($tenantId, $ownerUserId);
            }

            public function findAllSummariesInTenant(\AegisThread\Domain\Tenant\TenantId $tenantId): array
            {
                return $this->inner()->findAllSummariesInTenant($tenantId);
            }

            public function updateStatus(
                \AegisThread\Domain\Tenant\TenantId $tenantId,
                string $documentId,
                \AegisThread\Domain\Ingestion\DocumentStatus $status,
                ?IngestionReasonCode $reasonCode,
                ?string $extractedText,
                \DateTimeImmutable $updatedAt,
            ): void {
                throw new \RuntimeException('simulated storage outage');
            }

            public function remove(\AegisThread\Domain\Tenant\TenantId $tenantId, string $documentId): void
            {
                $this->inner()->remove($tenantId, $documentId);
            }
        };
        $container->set(DocumentRepository::class, $outage);

        // Real submission through the swapped kernel: the outage delegates
        // add() to the real adapter on the same connection, so the document
        // row joins the submission transaction and is genuinely persisted.
        $documentId = $this->submitAccepted('storage.txt', 'storage outage text');

        $process = $container->get(ProcessDocument::class);

        try {
            ($process)(new ProcessDocumentMessage($documentId, self::TENANT, self::USER));
            self::fail('Expected the transient storage failure to propagate.');
        } catch (\RuntimeException $e) {
            self::assertSame('simulated storage outage', $e->getMessage());
        }

        self::assertSame(
            'pending',
            $this->scalarString('SELECT status FROM documents WHERE id = ?', [$documentId]),
            'Transient failures are not terminal: the document stays pending for the retry.',
        );
        self::assertSame(0, $this->chunkCountFor($documentId));

        // Recovery: the redelivered task completes through a REAL worker
        // kernel (fresh wiring — the swap above does not apply to it), the
        // exact surface a retry reaches.
        $this->consumeOne();

        self::assertSame('completed', $this->scalarString('SELECT status FROM documents WHERE id = ?', [$documentId]));
        self::assertSame(1, $this->chunkCountFor($documentId));
    }

    /**
     * Submits through the real use case (202 path) and returns the id.
     */
    private function submitAccepted(string $filename, string $content): string
    {
        $submit = self::getContainer()->get(SubmitDocument::class);

        return ($submit)(new Actor(self::USER, self::TENANT), $filename, 'text/plain', $content)->documentId;
    }

    private function consumeOne(): void
    {
        // --limit=5: a terminal failure re-enqueues once (the retry that
        // then no-ops on the failed state, R9) — the queue must drain
        // fully inside one consume run.
        $consume = InProcessConsole::run('messenger:consume', [
            'receivers' => ['async_ingestion'],
            '--limit' => '5',
            '--time-limit' => '30',
            '--sleep' => '1',
        ], ['INGESTION_RETRY_DELAY_MS' => '10', 'INGESTION_RETRY_MULTIPLIER' => '1']);
        self::assertSame(0, $consume->exitCode, "consume failed:\n{$consume->output}");
    }

    private function assertTerminalState(string $documentId, IngestionReasonCode $expectedCode): void
    {
        $row = $this->connection->fetchAssociative(
            'SELECT status, reason_code, extracted_text FROM documents WHERE id = ?',
            [$documentId],
        );
        self::assertNotFalse($row, \sprintf('Document %s must exist.', $documentId));

        self::assertSame('failed', $row['status'], 'Terminal failures persist status=failed.');
        self::assertSame($expectedCode->value, $row['reason_code'], 'The EXACT machine-readable reason code must be persisted (R5).');
        self::assertNull($row['extracted_text'], 'No partial state: no extracted text.');
        self::assertSame(0, $this->chunkCountFor($documentId), 'No partial state: no chunk artifacts.');
        self::assertSame(0, $this->ingestionQueueCount(), 'The task was acknowledged (no zombie retries for terminal failures, R9).');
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
