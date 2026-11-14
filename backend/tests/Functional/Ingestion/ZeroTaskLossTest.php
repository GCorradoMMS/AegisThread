<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Ingestion;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\GetDocument;
use AegisThread\Application\Ingestion\SubmitDocument;
use AegisThread\Tests\Support\IngestionDatabaseTestCase;
use AegisThread\Tests\Support\InProcessConsole;
use PHPUnit\Framework\Attributes\Group;

/**
 * NF2 zero task loss, demonstrated: N enqueued tasks are durable rows
 * BEFORE any worker runs; they survive a full kernel (process) lifecycle
 * untouched — a bounded outage — and the resumed worker processes every
 * one of them to completion. Nothing is dropped, nothing duplicated.
 */
#[Group('requires-db')]
final class ZeroTaskLossTest extends IngestionDatabaseTestCase
{
    private const TENANT = 'a2000000-0000-4000-8000-000000000001';

    private const USER = 'a2000000-0000-4000-8000-0000000000a1';

    private const N = 5;

    public function testEnqueuedTasksSurviveAWorkerOutageAndAllCompleteAfterResume(): void
    {
        $this->seedActor(self::TENANT, self::USER, 'outage');

        $submit = self::getContainer()->get(SubmitDocument::class);
        $actor = new Actor(self::USER, self::TENANT);

        $documentIds = [];
        for ($i = 0; $i < self::N; ++$i) {
            $result = ($submit)($actor, \sprintf('outage-%02d.txt', $i), 'text/plain', "outage body $i");
            $documentIds[] = $result->documentId;
        }

        // Durable rows exist BEFORE any worker ran (R6, NF2).
        self::assertSame(self::N, $this->ingestionQueueCount());

        // Bounded outage: the whole process goes away and comes back; the
        // rows must be untouched (the outage demo's stop/start semantics,
        // in-process).
        self::ensureKernelShutdown();

        $revived = InProcessConsole::bootWithEnv();
        $connection = $revived->kernel->getContainer()->get('doctrine')->getConnection();
        \assert($connection instanceof \Doctrine\DBAL\Connection);
        $queued = $connection->fetchOne(
            "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'ingestion'",
        );
        \assert(\is_numeric($queued));
        self::assertSame(self::N, (int) $queued);

        // The worker resumes: every task is processed, none duplicated.
        $consume = InProcessConsole::run('messenger:consume', [
            'receivers' => ['async_ingestion'],
            '--limit' => (string) self::N,
            '--time-limit' => '60',
            '--sleep' => '1',
        ], ['INGESTION_RETRY_DELAY_MS' => '10', 'INGESTION_RETRY_MULTIPLIER' => '1']);
        self::assertSame(0, $consume->exitCode, "messenger:consume failed:\n{$consume->output}");
        $revived->shutdown();

        self::assertSame(0, $this->ingestionQueueCount(), 'No task may remain after the worker caught up.');

        $getDocument = self::getContainer()->get(GetDocument::class);

        foreach ($documentIds as $index => $documentId) {
            $view = ($getDocument)($actor, $documentId);
            self::assertSame('completed', $view->status, "Document #$index must be completed.");
        }

        // Exactly N documents exist — the redeliveries/retries cannot have
        // duplicated anything.
        self::assertSame(self::N, $this->scalarInt('SELECT COUNT(*) FROM documents'));
    }
}
