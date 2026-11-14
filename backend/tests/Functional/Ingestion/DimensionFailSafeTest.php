<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Ingestion;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\Message\ProcessDocumentMessage;
use AegisThread\Application\Ingestion\ProcessDocument;
use AegisThread\Application\Ingestion\SubmitDocument;
use AegisThread\Domain\Ai\EmbeddingGateway;
use AegisThread\Tests\Support\Fakes\ConfigurableEmbeddingGateway;
use AegisThread\Tests\Support\IngestionDatabaseTestCase;
use AegisThread\Tests\Support\InProcessConsole;
use PHPUnit\Framework\Attributes\Group;

/**
 * R18 dimension fail-safe, both disagreement directions, against the LIVE
 * schema:
 * - configuration ≠ schema (operator sets EMBEDDING_DIMENSION=1024, the
 *   column is vector(1536)): every terminal DIMENSION_MISMATCH, nothing
 *   stored;
 * - adapter ≠ configuration (a swapped adapter emits 512): terminal
 *   DIMENSION_MISMATCH, nothing stored.
 * Control: the schema reader reports the live column dimension (1536).
 */
#[Group('requires-db')]
final class DimensionFailSafeTest extends IngestionDatabaseTestCase
{
    private const TENANT = 'c3000000-0000-4000-8000-000000000001';

    private const USER = 'c3000000-0000-4000-8000-0000000000a1';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedActor(self::TENANT, self::USER, 'dimension');
    }

    public function testSchemaReaderReportsTheLiveColumnDimension(): void
    {
        $reader = self::getContainer()->get(\AegisThread\Application\Ingestion\EmbeddingSchemaReader::class);

        self::assertSame(1536, $reader->dimension(), 'The live schema column is vector(1536).');
    }

    public function testConfigurationSchemaDisagreementFailsSafeWritingNothing(): void
    {
        // The operator configured 1024; the live column is vector(1536):
        // submission and processing run under the SAME misconfiguration —
        // the pipeline must refuse to write ANY artifact.
        $env = ['EMBEDDING_DIMENSION' => '1024'];
        $documentId = '';

        $submitBooted = InProcessConsole::bootWithEnv($env);

        try {
            // The RAW kernel container strips private services after
            // compilation — the test service container is the accessor.
            $container = $submitBooted->kernel->getContainer()->get('test.service_container');
            \assert($container instanceof \Symfony\Component\DependencyInjection\ContainerInterface);

            $submit = $container->get(SubmitDocument::class);
            $documentId = ($submit)(new Actor(self::USER, self::TENANT), 'misconfig.txt', 'text/plain', 'failsafe text')->documentId;

            $consume = InProcessConsole::run('messenger:consume', [
                'receivers' => ['async_ingestion'],
                '--limit' => '5',
                '--time-limit' => '30',
                '--sleep' => '1',
            ], $env + ['INGESTION_RETRY_DELAY_MS' => '10', 'INGESTION_RETRY_MULTIPLIER' => '1']);
            self::assertSame(0, $consume->exitCode, "consume failed:\n{$consume->output}");
        } finally {
            $submitBooted->shutdown();
        }

        $this->assertDimensionMismatchTerminal($documentId);
    }

    public function testAdapterConfigurationDisagreementFailsSafeWritingNothing(): void
    {
        $submit = self::getContainer()->get(SubmitDocument::class);
        $result = ($submit)(new Actor(self::USER, self::TENANT), 'adapter-mismatch.txt', 'text/plain', 'failsafe text 2');

        $gateway = new ConfigurableEmbeddingGateway();
        $gateway->dimension = 512; // adapter ≠ configured (1536)
        self::getContainer()->set(EmbeddingGateway::class, $gateway);

        try {
            $process = self::getContainer()->get(ProcessDocument::class);
            ($process)(new ProcessDocumentMessage($result->documentId, self::TENANT, self::USER));
            self::fail('Expected TerminalProcessingFailure.');
        } catch (\AegisThread\Application\Ingestion\TerminalProcessingFailure $e) {
            self::assertStringContainsString('DIMENSION_MISMATCH', $e->getMessage());
        }

        // The submission's queue task is still queued (the terminal write
        // above was invoked directly, not through the transport). A real
        // worker delivery must no-op on the terminal state (R9) and ack.
        $this->consumeAll();

        $this->assertDimensionMismatchTerminal($result->documentId);
    }

    public function testUnreadableSchemaDimensionFailsSafeWritingNothing(): void
    {
        // The third R18 leg: the schema dimension is UNREADABLE (here: the
        // reader throws, simulating a migration-pending state). The
        // pipeline must not guess a dimension — terminal DIMENSION_MISMATCH,
        // nothing stored.
        $submit = self::getContainer()->get(SubmitDocument::class);
        $result = ($submit)(new Actor(self::USER, self::TENANT), 'schema-unknown.txt', 'text/plain', 'failsafe text 3');

        $throwingReader = new class implements \AegisThread\Application\Ingestion\EmbeddingSchemaReader {
            public function dimension(): int
            {
                throw new \AegisThread\Application\Ingestion\EmbeddingSchemaUnknownException('migrations pending');
            }
        };
        self::getContainer()->set(\AegisThread\Application\Ingestion\EmbeddingSchemaReader::class, $throwingReader);

        try {
            $process = self::getContainer()->get(ProcessDocument::class);
            ($process)(new ProcessDocumentMessage($result->documentId, self::TENANT, self::USER));
            self::fail('Expected TerminalProcessingFailure.');
        } catch (\AegisThread\Application\Ingestion\TerminalProcessingFailure $e) {
            self::assertStringContainsString('DIMENSION_MISMATCH', $e->getMessage());
        }

        // Drain the submission's queued task through a real worker delivery
        // (no-op on the terminal state, R9) before asserting the empty queue.
        $this->consumeAll();

        $this->assertDimensionMismatchTerminal($result->documentId);
    }

    /**
     * Processes the queued task through the real worker code path
     * (fresh kernel — container swaps above do not apply, which is exactly
     * the redelivery surface a real worker would use).
     */
    private function consumeAll(): void
    {
        $consume = InProcessConsole::run('messenger:consume', [
            'receivers' => ['async_ingestion'],
            '--limit' => '5',
            '--time-limit' => '30',
            '--sleep' => '1',
        ], ['INGESTION_RETRY_DELAY_MS' => '10', 'INGESTION_RETRY_MULTIPLIER' => '1']);
        self::assertSame(0, $consume->exitCode, "consume failed:\n{$consume->output}");
    }

    private function assertDimensionMismatchTerminal(string $documentId): void
    {
        $row = $this->connection->fetchAssociative(
            'SELECT status, reason_code, extracted_text FROM documents WHERE id = ?',
            [$documentId],
        );
        self::assertNotFalse($row, \sprintf('Document %s must exist.', $documentId));

        self::assertSame('failed', $row['status']);
        self::assertSame('DIMENSION_MISMATCH', $row['reason_code'], 'The fail-safe is terminal with the exact code (R18).');
        self::assertNull($row['extracted_text']);
        self::assertSame(0, $this->chunkCountFor($documentId), 'NOTHING was stored: no chunk artifact.');
        self::assertSame(0, $this->ingestionQueueCount());
    }
}
