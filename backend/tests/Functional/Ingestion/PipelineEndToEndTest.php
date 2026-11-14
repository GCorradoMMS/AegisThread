<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Ingestion;

use AegisThread\Tests\Support\IngestionDatabaseTestCase;
use AegisThread\Tests\Support\InProcessConsole;
use AegisThread\Tests\Support\JsonBody;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * The C-1 demonstrator over the REAL HTTP surface and the REAL worker code
 * path: submit via POST /api/documents → 202 pending → exactly one durable
 * queue row → messenger:consume → completed → the owner fetches the
 * document and its derived artifacts.
 */
#[Group('requires-db')]
final class PipelineEndToEndTest extends IngestionDatabaseTestCase
{
    private const TENANT = 'a1000000-0000-4000-8000-000000000001';

    private const USER = 'a1000000-0000-4000-8000-0000000000a1';

    public function testSubmissionBecomesAProcessedRetrievableDocument(): void
    {
        $this->seedActor(self::TENANT, self::USER, 'e2e');

        $client = self::getContainer()->get('test.client');
        \assert($client instanceof KernelBrowser);

        $marker = 'e2e-pipeline-body-7c4f21 unique sentence';

        // 1. Submit via HTTP (raw bytes, provisional identity header).
        $client->request('POST', '/api/documents', [], [], [
            'CONTENT_TYPE' => 'text/plain',
            'HTTP_X_AEGIS_USER' => self::USER,
        ], $marker);

        $response = $client->getResponse();
        self::assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $body = JsonBody::decode($response->getContent());
        self::assertSame(['documentId', 'status'], \array_keys($body));
        self::assertSame('pending', $body['status']);
        \assert(\is_string($body['documentId']));
        $documentId = $body['documentId'];

        // 2. The task is durable BEFORE any worker ran (R6).
        self::assertSame(1, $this->ingestionQueueCount());

        // 3. The real worker consumes it.
        $consume = InProcessConsole::run('messenger:consume', [
            'receivers' => ['async_ingestion'],
            '--limit' => '1',
            '--time-limit' => '30',
            '--sleep' => '1',
        ], ['INGESTION_RETRY_DELAY_MS' => '10', 'INGESTION_RETRY_MULTIPLIER' => '1']);
        self::assertSame(0, $consume->exitCode, "messenger:consume failed:\n{$consume->output}");

        self::assertSame(0, $this->ingestionQueueCount(), 'The task must be gone after processing.');

        // 4. Owner fetches the document state.
        $client->request('GET', '/api/documents/'.$documentId, [], [], [
            'HTTP_X_AEGIS_USER' => self::USER,
        ]);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $view = JsonBody::decode($client->getResponse()->getContent());
        self::assertSame(
            ['documentId', 'filename', 'contentType', 'sizeBytes', 'status', 'reasonCode', 'createdAt', 'updatedAt'],
            \array_keys($view),
        );
        self::assertSame($documentId, $view['documentId']);
        self::assertSame('completed', $view['status']);
        self::assertNull($view['reasonCode']);
        self::assertSame(\strlen($marker), $view['sizeBytes']);

        // 5. Owner fetches the derived artifacts.
        $client->request('GET', '/api/documents/'.$documentId.'/artifacts', [], [], [
            'HTTP_X_AEGIS_USER' => self::USER,
        ]);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $artifacts = JsonBody::decode($client->getResponse()->getContent());
        self::assertSame(['documentId', 'extractedText', 'chunks'], \array_keys($artifacts));
        self::assertSame($marker, $artifacts['extractedText']);
        $chunks = JsonBody::section($artifacts, 'chunks');
        self::assertNotEmpty($chunks);
        foreach ($chunks as $chunk) {
            self::assertIsArray($chunk);
            self::assertSame(['position', 'text', 'embeddingDimensions'], \array_keys($chunk));
            self::assertSame(1536, $chunk['embeddingDimensions']);
        }
        self::assertSame(
            $marker,
            \implode('', \array_map(static fn ($c) => \is_array($c) && \is_string($c['text'] ?? null) ? $c['text'] : '', $chunks)),
        );

        // 6. The list shows exactly the owner's document.
        $client->request('GET', '/api/documents', [], [], [
            'HTTP_X_AEGIS_USER' => self::USER,
        ]);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $list = JsonBody::decode($client->getResponse()->getContent());
        self::assertCount(1, $list);
        $first = $list[0] ?? null;
        self::assertIsArray($first);
        self::assertSame($documentId, $first['documentId'] ?? null);
    }

    public function testSubmissionAnswers202WithDurableQueueRowImmediately(): void
    {
        $this->seedActor(self::TENANT, self::USER, 'durable');

        $client = self::getContainer()->get('test.client');
        \assert($client instanceof KernelBrowser);

        $client->request('POST', '/api/documents', [], [], [
            'CONTENT_TYPE' => 'text/plain',
            'HTTP_X_AEGIS_USER' => self::USER,
        ], 'durability body');

        self::assertSame(202, $client->getResponse()->getStatusCode());
        self::assertSame(1, $this->ingestionQueueCount(), \sprintf(
            'The queue row must exist immediately after the 202 (atomic enqueue, R6).',
        ));
    }
}
