<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Ingestion;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\Message\ProcessDocumentMessage;
use AegisThread\Application\Ingestion\SubmitDocument;
use AegisThread\Domain\Ingestion\DocumentRepository;
use AegisThread\Domain\Ingestion\IngestionReasonCode;
use AegisThread\Tests\Support\IngestionDatabaseTestCase;
use AegisThread\Tests\Support\InProcessConsole;
use PHPUnit\Framework\Attributes\Group;

/**
 * R10 payload minimality, proven over the LIVE transport rows: a marker
 * submitted as document content appears NOWHERE in the ingestion queue
 * rows nor in the failure-transport rows — during or after processing.
 * Backed by the construction guard: the payload DTO is scalar-only.
 */
#[Group('requires-db')]
final class PayloadMinimalityTest extends IngestionDatabaseTestCase
{
    private const TENANT = 'a6000000-0000-4000-8000-000000000001';

    private const USER = 'a6000000-0000-4000-8000-0000000000a1';

    public function testMarkerContentNeverAppearsInQueueRowsOnEitherQueue(): void
    {
        $this->seedActor(self::TENANT, self::USER, 'marker');

        $marker = 'CONTENT-CANARY-zq81x marker sentence that must never be serialized';

        $submit = self::getContainer()->get(SubmitDocument::class);

        // (a) queued, unprocessed: the row sits in the ingestion queue.
        $result = ($submit)(new Actor(self::USER, self::TENANT), 'canary.txt', 'text/plain', $marker);
        self::assertSame(1, $this->ingestionQueueCount());
        $this->assertMarkerAbsentFromQueues($marker);

        // (b) processed: the row is consumed and gone; nothing reappeared.
        $consume = InProcessConsole::run('messenger:consume', [
            'receivers' => ['async_ingestion'],
            '--limit' => '1',
            '--time-limit' => '30',
            '--sleep' => '1',
        ], ['INGESTION_RETRY_DELAY_MS' => '10', 'INGESTION_RETRY_MULTIPLIER' => '1']);
        self::assertSame(0, $consume->exitCode, "consume failed:\n{$consume->output}");
        self::assertSame(0, $this->ingestionQueueCount());
        $this->assertMarkerAbsentFromQueues($marker);
    }

    public function testFailureTransportRowsCarryNoContentEither(): void
    {
        // Fill the failure transport via the REAL exhaustion path with the
        // REAL identifier payload of a document whose CONTENT carries the
        // marker — otherwise the marker-absent scan would be vacuous (a
        // payload that never contained the marker cannot prove anything).
        // A container-swapped failing repository makes every delivery fail
        // (transient class — TerminalFailuresTest's decorator precedent),
        // so the task exhausts its retry budget and files in the failed
        // queue (R10 covers both queues, ADR-0011 point 3).
        $marker = 'CONTENT-CANARY-failed-queue-scan-4k9d';

        $booted = InProcessConsole::bootWithEnv([
            'INGESTION_RETRY_COUNT' => '1',
            'INGESTION_RETRY_DELAY_MS' => '10',
            'INGESTION_RETRY_MULTIPLIER' => '1',
        ]);

        try {
            // The purge in setUp cleared identity rows too: the scenario's
            // actor must exist for the real submission below.
            $this->seedActor(self::TENANT, self::USER, 'failed-scan');

            $container = $booted->kernel->getContainer()->get('test.service_container');
            \assert($container instanceof \Symfony\Component\DependencyInjection\ContainerInterface);

            // Persistent pipeline failure: the status write throws on EVERY
            // delivery (transient class — the task must EXHAUST, not go
            // terminal). The swap happens BEFORE any resolution of the
            // repository id in this kernel (the test container refuses to
            // replace an initialized service, and SubmitDocument depends on
            // the repository). The outage wraps a REAL adapter constructed
            // directly over THIS kernel's connection (NOT a container
            // resolution — the test container maps the interface and
            // concrete ids onto ONE service, so resolving the concrete id
            // from inside the decorator would resolve back to the outage
            // itself): the submission's add() below joins the submission
            // transaction and genuinely persists the document row and task.
            $connection = $container->get('doctrine')->getConnection();
            \assert($connection instanceof \Doctrine\DBAL\Connection);

            $outage = new class($connection) implements DocumentRepository {
                public function __construct(
                    private readonly \Doctrine\DBAL\Connection $connection,
                ) {
                }

                private function inner(): DocumentRepository
                {
                    return new \AegisThread\Infrastructure\Persistence\Doctrine\DoctrineDocumentRepository($this->connection);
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
                    throw new \RuntimeException('simulated persistent outage');
                }

                public function remove(\AegisThread\Domain\Tenant\TenantId $tenantId, string $documentId): void
                {
                    $this->inner()->remove($tenantId, $documentId);
                }
            };
            $container->set(DocumentRepository::class, $outage);

            // A real submission: document row + queue row, content = marker.
            $submit = $container->get(SubmitDocument::class);

            $result = ($submit)(new Actor(self::USER, self::TENANT), 'canary-failed.txt', 'text/plain', $marker);
            $documentId = $result->documentId;

            // Consume to exhaustion (retry count 1 → 2 failing deliveries
            // → the failed queue) inside the SAME kernel: the swap applies.
            $consume = InProcessConsole::runOn($booted->kernel, 'messenger:consume', [
                'receivers' => ['async_ingestion'],
                '--limit' => '5',
                '--time-limit' => '60',
                '--sleep' => '1',
            ]);
            self::assertSame(0, $consume->exitCode, "consume failed:\n{$consume->output}");

            // The REAL payload exhausted into the failed queue: the scan
            // below is meaningful only with this row present.
            self::assertSame(0, $this->ingestionQueueCount(), 'The exhausted task must have left the ingestion queue.');
            self::assertSame(1, $this->failedQueueCount(), 'The real identifier payload must exhaust into the failed queue.');

            // The failed row is the identifier payload: it names the
            // document and NEVER the content marker.
            $body = $this->connection->fetchOne(
                'SELECT body FROM messenger_messages WHERE queue_name = ?',
                ['failed'],
            );
            self::assertIsString($body);
            self::assertStringContainsString($documentId, $body, 'The failed row must be the REAL identifier payload for this scan to be meaningful.');
            self::assertStringNotContainsString($marker, $body, 'The failed queue row leaked document content (R10 violation).');

            $this->assertMarkerAbsentFromQueues($marker);
        } finally {
            $booted->shutdown();
        }
    }

    public function testPayloadDtoIsScalarOnlyAndIdentifierShaped(): void
    {
        $reflection = new \ReflectionClass(ProcessDocumentMessage::class);

        $properties = $reflection->getProperties();
        self::assertCount(
            3,
            $properties,
            'The payload DTO must not grow members: minimality is enforced by construction.',
        );

        foreach ($properties as $property) {
            $type = $property->getType();
            self::assertInstanceOf(\ReflectionNamedType::class, $type);
            self::assertSame('string', $type->getName(), \sprintf('Property %s must be string.', $property->getName()));
            self::assertTrue($property->isReadOnly(), \sprintf('Property %s must be readonly.', $property->getName()));
        }

        self::assertSame(
            ['documentId', 'tenantId', 'ownerUserId'],
            \array_map(static fn ($p) => $p->getName(), $properties),
        );
    }

    /**
     * The scan itself: NO row on either queue may contain the marker.
     */
    private function assertMarkerAbsentFromQueues(string $marker): void
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT queue_name, body FROM messenger_messages WHERE queue_name IN ('ingestion', 'failed')",
        );

        foreach ($rows as $row) {
            $body = $row['body'];
            \assert(\is_string($body));
            $queueName = $row['queue_name'];
            \assert(\is_string($queueName));

            self::assertStringNotContainsString(
                $marker,
                $body,
                \sprintf('The %s queue row leaked document content (R10 violation).', $queueName),
            );
        }
    }
}
