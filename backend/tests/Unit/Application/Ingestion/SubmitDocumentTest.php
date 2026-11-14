<?php

declare(strict_types=1);

namespace AegisThread\Tests\Unit\Application\Ingestion;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\SubmissionRejectedException;
use AegisThread\Application\Ingestion\SubmissionRejectionReason;
use AegisThread\Application\Ingestion\SubmitDocument;
use AegisThread\Domain\Ingestion\PlainTextDocumentParser;
use AegisThread\Tests\Support\Fakes\FakeDocumentRepository;
use AegisThread\Tests\Support\Fakes\FakeIngestionSettings;
use AegisThread\Tests\Support\Fakes\FakeTransactionBoundary;
use AegisThread\Tests\Support\Fakes\RecordingProcessDocumentDispatcher;
use AegisThread\Tests\Support\Fakes\SequentialIdGenerator;
use PHPUnit\Framework\TestCase;

final class SubmitDocumentTest extends TestCase
{
    public function testHappyPathStoresPendingDocumentAndDispatchesIdentifiersOnly(): void
    {
        $documents = new FakeDocumentRepository();
        $dispatcher = new RecordingProcessDocumentDispatcher();
        $transaction = new FakeTransactionBoundary();
        $submit = $this->useCase($documents, $dispatcher, $transaction);

        $result = $submit(
            new Actor('user-1', 'tenant-1'),
            'notes.txt',
            'text/plain',
            'the document body',
        );

        self::assertSame('pending', $result->status);
        self::assertSame($result->documentId, $documents->documents['tenant-1|'.$result->documentId]->id());
        self::assertSame('the document body', $documents->documents['tenant-1|'.$result->documentId]->sourceContent());

        self::assertCount(1, $dispatcher->dispatched, 'The task must be enqueued before acknowledgment (R6).');
        self::assertSame(
            [$result->documentId, 'tenant-1', 'user-1'],
            [$dispatcher->dispatched[0]->documentId, $dispatcher->dispatched[0]->tenantId, $dispatcher->dispatched[0]->ownerUserId],
        );
        self::assertSame(1, $transaction->executions, 'Document + task commit in ONE transaction (ADR-0011).');
    }

    public function testEmptyBodyIsRejectedWith400Reason(): void
    {
        $submit = $this->useCase(new FakeDocumentRepository(), new RecordingProcessDocumentDispatcher());

        try {
            $submit(new Actor('user-1', 'tenant-1'), 'a.txt', 'text/plain', '');
            self::fail('Expected SubmissionRejectedException.');
        } catch (SubmissionRejectedException $e) {
            self::assertSame(SubmissionRejectionReason::EmptyBody, $e->reason);
        }
    }

    public function testOversizeBodyIsRejectedWith413Reason(): void
    {
        $settings = new FakeIngestionSettings(maxDocumentBytes: 10);
        $documents = new FakeDocumentRepository();
        $dispatcher = new RecordingProcessDocumentDispatcher();
        $submit = $this->useCase($documents, $dispatcher, settings: $settings);

        try {
            $submit(new Actor('user-1', 'tenant-1'), 'a.txt', 'text/plain', \str_repeat('x', 11));
            self::fail('Expected SubmissionRejectedException.');
        } catch (SubmissionRejectedException $e) {
            self::assertSame(SubmissionRejectionReason::DocumentTooLarge, $e->reason);
        }

        self::assertSame([], $documents->documents, 'Rejected submissions store nothing.');
        self::assertCount(0, $dispatcher->dispatched, 'Rejected submissions enqueue nothing.');
    }

    public function testUnsupportedContentTypeIsRejectedWith415Reason(): void
    {
        $documents = new FakeDocumentRepository();
        $dispatcher = new RecordingProcessDocumentDispatcher();
        $submit = $this->useCase($documents, $dispatcher);

        try {
            $submit(new Actor('user-1', 'tenant-1'), 'data.bin', 'application/octet-stream', 'bytes');
            self::fail('Expected SubmissionRejectedException.');
        } catch (SubmissionRejectedException $e) {
            self::assertSame(SubmissionRejectionReason::UnsupportedContentType, $e->reason);
        }

        self::assertSame([], $documents->documents);
        self::assertCount(0, $dispatcher->dispatched);
    }

    public function testContentTypeParametersDoNotAffectSupport(): void
    {
        $submit = $this->useCase(new FakeDocumentRepository(), new RecordingProcessDocumentDispatcher());

        $result = $submit(new Actor('user-1', 'tenant-1'), 'a.txt', 'text/plain; charset=utf-8', 'body');

        self::assertSame('pending', $result->status);
    }

    /**
     * B2 (security hardening): the stored content type is the stripped,
     * lower-cased base type capped at the column width — a hostile or
     * oversized Content-Type header cannot fail the INSERT with a raw
     * VARCHAR(255) length error. The 415 classification is unaffected.
     */
    public function testOversizedContentTypeHeaderIsNormalizedNotFatal(): void
    {
        $documents = new FakeDocumentRepository();
        $dispatcher = new RecordingProcessDocumentDispatcher();
        $submit = $this->useCase($documents, $dispatcher);

        $hostileHeader = 'text/plain; boundary='.str_repeat('x', 400);

        $result = $submit(new Actor('user-1', 'tenant-1'), 'a.txt', $hostileHeader, 'body');

        $stored = $documents->documents['tenant-1|'.$result->documentId] ?? null;
        self::assertNotNull($stored, 'The submission must be accepted, never a raw insert failure.');
        self::assertSame('text/plain', $stored->contentType(), 'Parameters are stripped: the base type is stored.');
    }

    /**
     * B3 (security hardening): a filename that is not valid UTF-8 cannot
     * be stored in PostgreSQL TEXT at all — it sanitizes to the same
     * 'document' fallback the empty-name branch uses, instead of a raw
     * insert error.
     */
    public function testInvalidUtf8FilenameSanitizesToFallback(): void
    {
        $documents = new FakeDocumentRepository();
        $dispatcher = new RecordingProcessDocumentDispatcher();
        $submit = $this->useCase($documents, $dispatcher);

        $invalidUtf8 = "bad-\xF0\x90\x28\xBC-name.txt";

        $result = $submit(new Actor('user-1', 'tenant-1'), $invalidUtf8, 'text/plain', 'body');

        $stored = $documents->documents['tenant-1|'.$result->documentId] ?? null;
        self::assertNotNull($stored, 'The submission must be accepted, never a raw insert failure.');
        self::assertSame('document', $stored->filename(), 'Invalid UTF-8 sanitizes like the empty-name branch.');
        self::assertTrue(1 === preg_match('//u', $stored->filename()), 'The stored filename is always valid UTF-8.');
    }

    public function testDispatchFailureInsideTransactionRejectsTheWholeSubmission(): void
    {
        // Simulates a transport failure mid-transaction: the boundary
        // rolls back, nothing is stored, no acknowledgement data returned.
        $documents = new FakeDocumentRepository();
        $dispatcher = new RecordingProcessDocumentDispatcher(new \RuntimeException('transport down'));
        $transaction = new FakeTransactionBoundary();
        $submit = $this->useCase($documents, $dispatcher, $transaction);

        try {
            $submit(new Actor('user-1', 'tenant-1'), 'a.txt', 'text/plain', 'body');
            self::fail('Expected the transport failure to propagate.');
        } catch (\RuntimeException) {
        }

        self::assertSame(1, $transaction->rollbacks, 'A failed enqueue rolls the whole submission back (R6 atomic enqueue).');
        self::assertSame([], $dispatcher->dispatched, 'A failed enqueue leaves no task behind.');
    }

    private function useCase(
        FakeDocumentRepository $documents,
        RecordingProcessDocumentDispatcher $dispatcher,
        FakeTransactionBoundary $transaction = new FakeTransactionBoundary(),
        ?FakeIngestionSettings $settings = null,
    ): SubmitDocument {
        return new SubmitDocument(
            documents: $documents,
            parser: new PlainTextDocumentParser(),
            settings: $settings ?? new FakeIngestionSettings(),
            transaction: $transaction,
            dispatcher: $dispatcher,
            ids: new SequentialIdGenerator(),
        );
    }
}
