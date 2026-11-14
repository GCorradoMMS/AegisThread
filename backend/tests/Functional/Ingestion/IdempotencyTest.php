<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Ingestion;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\Message\ProcessDocumentMessage;
use AegisThread\Application\Ingestion\SubmitDocument;
use AegisThread\Tests\Support\IngestionDatabaseTestCase;
use AegisThread\Tests\Support\InProcessConsole;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * R9 idempotency under redelivery: processing is the idempotent write —
 * three deliveries (one real, two forced redeliveries), INCLUDING a
 * pre-seeded partial artifact set from a simulated crashed attempt,
 * leave EXACTLY one artifact set and one completed document.
 */
#[Group('requires-db')]
final class IdempotencyTest extends IngestionDatabaseTestCase
{
    private const TENANT = 'a5000000-0000-4000-8000-000000000001';

    private const USER = 'a5000000-0000-4000-8000-0000000000a1';

    public function testRedeliveriesWithPreSeededPartialRowsProduceExactlyOneArtifactSet(): void
    {
        $this->seedActor(self::TENANT, self::USER, 'idem');

        $submit = self::getContainer()->get(SubmitDocument::class);
        $actor = new Actor(self::USER, self::TENANT);

        $result = ($submit)($actor, 'idempotent.txt', 'text/plain', 'first chunk text. second chunk text.');
        $documentId = $result->documentId;

        // Simulate a crashed previous attempt: a partial (stale) artifact
        // set exists BEFORE the first real delivery.
        $this->connection->executeStatement(
            'INSERT INTO document_chunks (id, tenant_id, document_id, position, text, embedding)'
            ." VALUES ('eeeeeeee-0000-4000-8000-000000000001', ?, ?, 0, ?, ?::vector)",
            [
                self::TENANT,
                $documentId,
                'STALE partial chunk from a crashed attempt',
                '['.\implode(',', \array_fill(0, 1536, 0.5)).']',
            ],
        );

        $consume = static fn (): \AegisThread\Tests\Support\ConsoleResult => InProcessConsole::run('messenger:consume', [
            'receivers' => ['async_ingestion'],
            '--limit' => '1',
            '--time-limit' => '30',
            '--sleep' => '1',
        ], ['INGESTION_RETRY_DELAY_MS' => '10', 'INGESTION_RETRY_MULTIPLIER' => '1']);

        // First delivery (over the stale partial set).
        $first = $consume();
        self::assertSame(0, $first->exitCode, "consume failed:\n{$first->output}");
        self::assertSame('completed', $this->documentStatus($documentId));
        self::assertSame(1, $this->chunkCountFor($documentId), 'Exactly one chunk set after the first delivery.');
        self::assertSame(
            0,
            $this->scalarInt(
                'SELECT COUNT(*) FROM document_chunks WHERE document_id = ? AND text LIKE ?',
                [$documentId, 'STALE%'],
            ),
            'The stale partial set must be fully replaced, never merged.',
        );

        // Redeliveries: re-enqueue the SAME task twice through the real
        // bus (what a transport redelivery re-inserts).
        $bus = self::getContainer()->get(MessageBusInterface::class);

        foreach ([1, 2] as $redelivery) {
            $bus->dispatch(new ProcessDocumentMessage($documentId, self::TENANT, self::USER));
            self::assertSame(1, $this->ingestionQueueCount(), \sprintf('Redelivery #%d must enqueue exactly one task.', $redelivery));

            $run = $consume();
            self::assertSame(0, $run->exitCode, "redelivery consume failed:\n{$run->output}");

            self::assertSame('completed', $this->documentStatus($documentId), 'Redelivery never resurrects or rewrites state.');
            self::assertSame(1, $this->chunkCountFor($documentId), \sprintf('Redelivery #%d must not duplicate artifacts.', $redelivery));
            self::assertSame(0, $this->ingestionQueueCount());
        }

        // The surviving artifact set is the complete, correct one.
        $texts = $this->connection->fetchFirstColumn(
            'SELECT text FROM document_chunks WHERE document_id = ? ORDER BY position',
            [$documentId],
        );
        self::assertSame(['first chunk text. second chunk text.'], $texts);
    }

    private function documentStatus(string $documentId): string
    {
        $status = $this->connection->fetchOne('SELECT status FROM documents WHERE id = ?', [$documentId]);
        \assert(\is_string($status));

        return $status;
    }
}
