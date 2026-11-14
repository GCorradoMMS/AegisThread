<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Ingestion;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\SubmitDocument;
use AegisThread\Domain\Ingestion\DocumentContentRepository;
use AegisThread\Domain\Tenant\TenantId;
use AegisThread\Tests\Support\ConsoleResult;
use AegisThread\Tests\Support\IngestionDatabaseTestCase;
use AegisThread\Tests\Support\InProcessConsole;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * R17, the AC-15 proof: the REBUILD path actually rebuilds. A completed
 * document's derived state (chunks + embeddings + extracted text) is
 * destroyed with raw SQL and restored by the operator command —
 * deterministically identical, because the chunker and the embedding
 * adapter are deterministic by construction (same text → same artifacts).
 *
 * Scope behavior: an unknown id yields empty outcomes with success exit;
 * absent source content yields the documented 'content-absent' outcome
 * label; a failing document is CONTAINED (its own failure outcome) while
 * the remaining documents still rebuild (exit non-zero overall).
 */
#[Group('requires-db')]
final class RebuildArtifactsTest extends IngestionDatabaseTestCase
{
    private const TENANT = 'e1000000-0000-4000-8000-000000000001';

    private const USER = 'e1000000-0000-4000-8000-0000000000e1';

    public function testRebuildRestoresIdenticalArtifactsForOneDocument(): void
    {
        $this->seedActor(self::TENANT, self::USER, 'rebuild');

        // ~23k characters: the deterministic chunker (20 000 chars/chunk)
        // produces TWO chunks — both artifact shapes are exercised.
        $content = \str_repeat('rebuildable sentence. ', 1100);
        $documentId = $this->submitAccepted($content);

        $this->consumeAll();
        self::assertSame('completed', $this->documentStatus($documentId), 'Precondition: the document completed.');

        $chunksBefore = $this->chunkRows($documentId);
        $extractedBefore = $this->scalarString('SELECT extracted_text FROM documents WHERE id = ?', [$documentId]);
        self::assertCount(2, $chunksBefore, 'Precondition: the content spans more than one chunk.');

        // Destroy derived state — the corruption/restore scenario the
        // rebuild path exists for.
        $this->connection->executeStatement('DELETE FROM document_chunks WHERE document_id = ?', [$documentId]);
        $this->connection->executeStatement('UPDATE documents SET extracted_text = NULL WHERE id = ?', [$documentId]);
        self::assertSame(0, $this->chunkCountFor($documentId));
        self::assertNull(
            $this->connection->fetchOne('SELECT extracted_text FROM documents WHERE id = ?', [$documentId]),
            'Precondition: extracted text destroyed.',
        );

        $rebuild = InProcessConsole::run('aegis:ingestion:rebuild-artifacts', ['--document' => $documentId]);

        self::assertSame(0, $rebuild->exitCode, "rebuild failed:\n{$rebuild->output}");
        self::assertStringContainsString('rebuilt', $rebuild->output, 'The outcome table reports the rebuild.');

        // Chunk texts AND embeddings must be identical: the deterministic
        // chunker re-derives the same texts and the deterministic adapter
        // re-derives the same vectors.
        self::assertSame($chunksBefore, $this->chunkRows($documentId), 'The rebuilt artifacts must be identical.');
        self::assertSame($extractedBefore, $this->scalarString('SELECT extracted_text FROM documents WHERE id = ?', [$documentId]), 'The extracted text must be restored.');
        self::assertSame('completed', $this->documentStatus($documentId), 'The rebuild must not change ingestion state.');
        self::assertSame(0, $this->ingestionQueueCount(), 'The rebuild path must not enqueue new work.');
    }

    public function testUnknownDocumentIdYieldsEmptyOutcomesAndSuccessExit(): void
    {
        $this->seedActor(self::TENANT, self::USER, 'rebuild-unknown');

        $rebuild = InProcessConsole::run('aegis:ingestion:rebuild-artifacts', [
            '--document' => 'e1ffffff-0000-4000-8000-0000000000d1',
        ]);

        self::assertSame(0, $rebuild->exitCode, 'An unknown id is not an error: empty outcomes, success exit.');
        self::assertStringContainsString('No completed documents matched', $rebuild->output);
    }

    public function testAbsentContentYieldsTheDocumentedOutcomeLabel(): void
    {
        $this->seedActor(self::TENANT, self::USER, 'rebuild-absent');
        $documentId = $this->submitAccepted('absent-content body');
        $this->consumeAll();
        self::assertSame('completed', $this->documentStatus($documentId));

        // The content store does not resolve the bytes — the rebuild
        // reports the documented label instead of failing.
        $absent = new class implements DocumentContentRepository {
            public function load(TenantId $tenantId, string $documentId): ?string
            {
                return null;
            }
        };
        self::getContainer()->set(DocumentContentRepository::class, $absent);

        $rebuild = $this->runRebuildInCurrentKernel(['--document' => $documentId]);

        self::assertSame(0, $rebuild->exitCode);
        self::assertStringContainsString('content-absent', $rebuild->output, 'The documented outcome label.');
    }

    public function testAFailingDocumentIsContainedWhileTheRemainingDocumentsRebuild(): void
    {
        $this->seedActor(self::TENANT, self::USER, 'rebuild-contained');

        $healthyId = $this->submitAccepted('healthy rebuildable body');

        // A completed document whose content type the parser rejects —
        // a TERMINAL DOMAIN failure class for the rebuild pipeline.
        $brokenId = 'e1ffe000-0000-4000-8000-0000000000d1';
        $this->seedRawDocument($brokenId, self::TENANT, self::USER, 'broken pipeline input', 'application/octet-stream', 'completed');
        $this->connection->executeStatement(
            'UPDATE documents SET extracted_text = ? WHERE id = ?',
            ['broken pipeline input', $brokenId],
        );

        $this->consumeAll();
        self::assertSame('completed', $this->documentStatus($healthyId));
        self::assertSame('completed', $this->documentStatus($brokenId));

        $rebuild = $this->runRebuildInCurrentKernel(['--all' => null]);

        // The failing document does NOT abort the run: both documents get
        // outcomes; the overall exit is non-zero.
        self::assertNotSame(0, $rebuild->exitCode, 'Any failed document must fail the command exit.');
        self::assertStringContainsString($healthyId, $rebuild->output);
        self::assertStringContainsString($brokenId, $rebuild->output);
        self::assertStringContainsString('rebuilt', $rebuild->output, 'The healthy document still rebuilt.');
        self::assertStringContainsString('failed:UNSUPPORTED_CONTENT_TYPE', $rebuild->output, 'The failure outcome carries the reason code only (NF3-safe).');
        self::assertStringNotContainsString('broken pipeline input', $rebuild->output, 'The output never echoes content (NF3).');
    }

    /**
     * Runs the rebuild command against the CURRENT kernel — container
     * swaps (absent content stub, seed-dependent state) apply.
     *
     * @param array<string, string|null> $arguments
     */
    private function runRebuildInCurrentKernel(array $arguments): ConsoleResult
    {
        $kernel = self::getContainer()->get(KernelInterface::class);

        return InProcessConsole::runOn($kernel, 'aegis:ingestion:rebuild-artifacts', $arguments);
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

    /**
     * Submits through the real use case (202 path) and returns the id.
     */
    private function submitAccepted(string $content): string
    {
        $submit = self::getContainer()->get(SubmitDocument::class);

        return ($submit)(new Actor(self::USER, self::TENANT), 'rebuild.txt', 'text/plain', $content)->documentId;
    }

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

    private function documentStatus(string $documentId): string
    {
        $status = $this->connection->fetchOne('SELECT status FROM documents WHERE id = ?', [$documentId]);
        \assert(\is_string($status));

        return $status;
    }

    /**
     * The chunk artifacts as stored: position, text, and the raw embedding
     * text literal. Chunk IDENTITIES are deliberately excluded: each
     * pipeline run assigns fresh UUIDv7 ids — rebuild equality is about
     * the derived CONTENT (text, embedding), not record identity.
     *
     * @return list<array{position: int, text: string, embedding_text: string}>
     */
    private function chunkRows(string $documentId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT position, text, embedding::text AS embedding_text'
            .' FROM document_chunks WHERE document_id = ? ORDER BY position',
            [$documentId],
        );

        return \array_map(static fn (array $row): array => [
            'position' => self::int($row['position']),
            'text' => self::str($row['text']),
            'embedding_text' => self::str($row['embedding_text']),
        ], $rows);
    }

    private static function str(mixed $value): string
    {
        \assert(\is_string($value));

        return $value;
    }

    private static function int(mixed $value): int
    {
        \assert(\is_int($value));

        return $value;
    }
}
