<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Ingestion;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\DeleteDocument;
use AegisThread\Application\Ingestion\Message\ProcessDocumentMessage;
use AegisThread\Application\Ingestion\SubmitDocument;
use AegisThread\Tests\Support\IngestionDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * R11 delete-wins over the LIVE queue: deleting a document purges its
 * queued AND failed task rows in the same transaction — no replayable
 * work outlives the document, on either queue.
 */
#[Group('requires-db')]
final class QueuedAndFailedWorkTest extends IngestionDatabaseTestCase
{
    private const TENANT = 'a4000000-0000-4000-8000-000000000001';

    private const USER = 'a4000000-0000-4000-8000-0000000000a1';

    public function testDeletingADocumentPurgesItsQueuedWork(): void
    {
        $this->seedActor(self::TENANT, self::USER, 'purge-queued');

        $submit = self::getContainer()->get(SubmitDocument::class);

        $result = ($submit)(new Actor(self::USER, self::TENANT), 'queued.txt', 'text/plain', 'queued body');
        $documentId = $result->documentId;

        self::assertSame(1, $this->ingestionQueueCount(), 'Precondition: the task is queued.');

        $delete = self::getContainer()->get(DeleteDocument::class);
        ($delete)(new Actor(self::USER, self::TENANT), $documentId);

        self::assertSame(0, $this->ingestionQueueCount(), 'The queued task must not outlive the document (R11).');
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM documents WHERE id = ?', [$documentId]));
    }

    public function testDeletingADocumentPurgesItsFailedWork(): void
    {
        $this->seedActor(self::TENANT, self::USER, 'purge-failed');

        $documentId = 'f4000000-0000-4000-8000-0000000000d1';

        // A terminal failure: NUL bytes make the parser fail terminally;
        // the task is enqueued in the REAL transport shape and consumed,
        // driving the document to the failed state.
        $this->seedRawDocument($documentId, self::TENANT, self::USER, "broken\x00body");
        $this->seedTransportRow('ingestion', new ProcessDocumentMessage($documentId, self::TENANT, self::USER));

        $this->consumeAll();

        self::assertSame('failed', $this->documentStatus($documentId), 'Precondition: the document failed terminally.');

        // A failed-queue row referencing exactly this document (the shape
        // an exhausted retryable task would have — the REAL transport
        // format: an escaped Envelope carrying the message), seeded
        // directly, since terminal ingestion tasks acknowledge instead of
        // exhausting (see FailureTransportTest's design note).
        $failedRowId = $this->seedTransportRow(
            'failed',
            new ProcessDocumentMessage($documentId, self::TENANT, self::USER),
        );
        // An UNRELATED failed row must survive the purge untouched.
        $unrelatedRowId = $this->seedTransportRow(
            'failed',
            new ProcessDocumentMessage(
                'f4aaaaaa-0000-4000-8000-0000000000d9',
                'f4bbbbbb-0000-4000-8000-0000000000e1',
                'f4cccccc-0000-4000-8000-0000000000e2',
            ),
        );

        $delete = self::getContainer()->get(DeleteDocument::class);
        ($delete)(new Actor(self::USER, self::TENANT), $documentId);

        self::assertSame(
            0,
            $this->scalarInt('SELECT COUNT(*) FROM messenger_messages WHERE id = ?', [$failedRowId]),
            'The failed-queue task referencing the deleted document must be purged (R11).',
        );
        self::assertSame(
            1,
            $this->scalarInt('SELECT COUNT(*) FROM messenger_messages WHERE id = ?', [$unrelatedRowId]),
            'The purge must be exact: unrelated queue rows stay untouched.',
        );
    }

    private function consumeAll(): void
    {
        $consume = \AegisThread\Tests\Support\InProcessConsole::run('messenger:consume', [
            'receivers' => ['async_ingestion'],
            '--limit' => '3',
            '--time-limit' => '30',
            '--sleep' => '1',
        ], ['INGESTION_RETRY_DELAY_MS' => '10', 'INGESTION_RETRY_MULTIPLIER' => '1']);
        self::assertSame(0, $consume->exitCode, "consume failed:\n{$consume->output}");
    }

    private function documentStatus(string $documentId): string
    {
        $status = $this->connection->fetchOne('SELECT status FROM documents WHERE id = ?', [$documentId]);
        \assert(\is_string($status));

        return $status;
    }
}
