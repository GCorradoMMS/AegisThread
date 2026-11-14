<?php

declare(strict_types=1);

namespace AegisThread\Tests\Unit\Application\Ingestion;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\DocumentAccessDeniedException;
use AegisThread\Application\Ingestion\DocumentAccessGuard;
use AegisThread\Application\Ingestion\GetDocument;
use AegisThread\Domain\Ingestion\Document;
use AegisThread\Tests\Support\Fakes\FakeDocumentRepository;
use AegisThread\Tests\Support\Fakes\RecordingDenialRecorder;
use PHPUnit\Framework\TestCase;

/**
 * R13/R14 flow at the use-case level: deny = record FIRST, then the
 * static denial exception (the HTTP 404 mapping is a controller concern).
 *
 * Document references are WELL-FORMED UUIDs here: the guard validates the
 * reference format at the edge (B1), and the malformed-input path has its
 * own dedicated test below.
 */
final class GetDocumentTest extends TestCase
{
    private const DOC_1 = 'd0000000-0000-4000-8000-0000000000d1';

    private const DOC_2 = 'd0000000-0000-4000-8000-0000000000d2';

    private const DOC_3 = 'd0000000-0000-4000-8000-0000000000d3';

    private const DOC_MISSING = 'd0000000-0000-4000-8000-0000000000d9';

    private FakeDocumentRepository $documents;

    private RecordingDenialRecorder $denials;

    private GetDocument $getDocument;

    protected function setUp(): void
    {
        $this->documents = new FakeDocumentRepository();
        $this->denials = new RecordingDenialRecorder();
        $this->getDocument = new GetDocument(new DocumentAccessGuard($this->documents, $this->denials));
    }

    public function testOwnedDocumentIsReturnedWithAllowlistedFields(): void
    {
        $createdAt = new \DateTimeImmutable('2026-11-01T09:00:00Z');
        $this->seed('tenant-1', 'user-1', self::DOC_1, $createdAt);

        $view = ($this->getDocument)(new Actor('user-1', 'tenant-1'), self::DOC_1);

        self::assertSame(self::DOC_1, $view->documentId);
        self::assertSame('a.txt', $view->filename);
        self::assertSame('text/plain', $view->contentType);
        self::assertSame(11, $view->sizeBytes);
        self::assertSame('pending', $view->status);
        self::assertNull($view->reasonCode);
        self::assertSame([], $this->denials->denials, 'Allowed access records no denial.');
    }

    public function testAbsentDocumentDeniesWithRecordedDenial(): void
    {
        try {
            ($this->getDocument)(new Actor('user-1', 'tenant-1'), self::DOC_MISSING);
            self::fail('Expected DocumentAccessDeniedException.');
        } catch (DocumentAccessDeniedException $e) {
            self::assertSame('document not accessible', $e->getMessage(), 'The denial message is static (R14).');
        }

        self::assertCount(1, $this->denials->denials);
        self::assertSame('tenant-1', $this->denials->denials[0]['tenantId']);
        self::assertSame('user-1', $this->denials->denials[0]['actorUserId']);
        self::assertSame(self::DOC_MISSING, $this->denials->denials[0]['objectId'], 'A well-formed absent reference is recorded verbatim.');
        self::assertSame('document.read', $this->denials->denials[0]['action']);
    }

    public function testCrossUserDocumentDeniesWithRecordedDenial(): void
    {
        $this->seed('tenant-1', 'user-2', self::DOC_2);

        try {
            ($this->getDocument)(new Actor('user-1', 'tenant-1'), self::DOC_2);
            self::fail('Expected DocumentAccessDeniedException.');
        } catch (DocumentAccessDeniedException) {
        }

        self::assertCount(1, $this->denials->denials);
        self::assertSame(self::DOC_2, $this->denials->denials[0]['objectId']);
    }

    public function testCrossTenantDocumentDoesNotResolveAndDenies(): void
    {
        // The document exists — in ANOTHER tenant. The scoped lookup must
        // not return it (R12); the denial names the requested reference.
        $this->seed('tenant-2', 'user-1', self::DOC_3);

        try {
            ($this->getDocument)(new Actor('user-1', 'tenant-1'), self::DOC_3);
            self::fail('Expected DocumentAccessDeniedException.');
        } catch (DocumentAccessDeniedException) {
        }

        self::assertCount(1, $this->denials->denials);
        self::assertSame('tenant-1', $this->denials->denials[0]['tenantId'], 'The denial carries the ACTOR tenant, not the target tenant.');
    }

    public function testUnresolvedActorDeniesWithUnidentifiedActorRecord(): void
    {
        $this->seed('tenant-1', 'user-1', self::DOC_1);

        try {
            ($this->getDocument)(null, self::DOC_1);
            self::fail('Expected DocumentAccessDeniedException.');
        } catch (DocumentAccessDeniedException) {
        }

        self::assertCount(1, $this->denials->denials);
        self::assertNull($this->denials->denials[0]['actorUserId']);
        self::assertNull($this->denials->denials[0]['tenantId']);
        self::assertSame(self::DOC_1, $this->denials->denials[0]['objectId'], 'Unresolved-identity attempts still record the object reference (R14).');
    }

    /**
     * B1 (security hardening): a MALFORMED document reference denies on
     * the same recorded path — the storage lookup must never see it (a
     * raw uuid cast would 500 with no denial record). The record carries
     * the collection sentinel: a malformed reference names no object and
     * cannot be stored in the UUID-typed column at all.
     */
    public function testMalformedDocumentReferenceDeniesWithSentinelRecordAndNoLookup(): void
    {
        try {
            ($this->getDocument)(new Actor('user-1', 'tenant-1'), 'not-a-uuid-at-all');
            self::fail('Expected DocumentAccessDeniedException.');
        } catch (DocumentAccessDeniedException) {
        }

        self::assertCount(1, $this->denials->denials, 'The denial is recorded first (R14).');
        self::assertSame('tenant-1', $this->denials->denials[0]['tenantId']);
        self::assertSame('user-1', $this->denials->denials[0]['actorUserId']);
        self::assertSame(
            DocumentAccessGuard::COLLECTION_OBJECT_ID,
            $this->denials->denials[0]['objectId'],
            'A malformed reference records the collection sentinel.',
        );
        self::assertSame([], $this->documents->findByIdCalls ?? [], 'No storage lookup may run for a malformed reference.');
    }

    private function seed(string $tenantId, string $ownerUserId, string $documentId, ?\DateTimeImmutable $createdAt = null): void
    {
        $this->documents->add(new Document(
            id: $documentId,
            tenantId: $tenantId,
            ownerUserId: $ownerUserId,
            filename: 'a.txt',
            contentType: 'text/plain',
            sourceContent: 'hello bytes',
            createdAt: $createdAt ?? new \DateTimeImmutable('2026-11-01T09:00:00Z'),
        ));
    }
}
