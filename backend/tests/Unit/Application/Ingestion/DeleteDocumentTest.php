<?php

declare(strict_types=1);

namespace AegisThread\Tests\Unit\Application\Ingestion;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\DeleteDocument;
use AegisThread\Application\Ingestion\DocumentAccessDeniedException;
use AegisThread\Application\Ingestion\DocumentAccessGuard;
use AegisThread\Domain\Ingestion\Document;
use AegisThread\Tests\Support\Fakes\FakeDocumentChunkRepository;
use AegisThread\Tests\Support\Fakes\FakeDocumentRepository;
use AegisThread\Tests\Support\Fakes\FakeQueuedWorkPurger;
use AegisThread\Tests\Support\Fakes\FakeTransactionBoundary;
use AegisThread\Tests\Support\Fakes\RecordingDenialRecorder;
use PHPUnit\Framework\TestCase;

final class DeleteDocumentTest extends TestCase
{
    private const DOC_ID = 'd1000000-0000-4000-8000-0000000000d1';

    public function testDeleteRemovesDocumentAndPurgesQueuedWorkInOneTransaction(): void
    {
        $documents = new FakeDocumentRepository();
        $documents->add($this->document('tenant-1', 'user-1', self::DOC_ID));
        $chunks = new FakeDocumentChunkRepository();
        $chunks->replaceForDocument(new \AegisThread\Domain\Tenant\TenantId('tenant-1'), self::DOC_ID, []);
        $purger = new FakeQueuedWorkPurger();
        $transaction = new FakeTransactionBoundary();
        $delete = new DeleteDocument(
            new DocumentAccessGuard($documents, new RecordingDenialRecorder()),
            $transaction,
            $purger,
            $documents,
        );

        ($delete)(new Actor('user-1', 'tenant-1'), self::DOC_ID);

        self::assertNull($documents->findById(new \AegisThread\Domain\Tenant\TenantId('tenant-1'), self::DOC_ID));
        self::assertSame([['tenantId' => 'tenant-1', 'documentId' => self::DOC_ID]], $purger->purgings, 'Delete-wins: queued+failed work must be purged (R11).');
        self::assertSame(1, $transaction->executions, 'Remove + purge commit as ONE unit.');
    }

    public function testCrossUserDeleteDeniesAndPurgesNothing(): void
    {
        $documents = new FakeDocumentRepository();
        $documents->add($this->document('tenant-1', 'user-2', self::DOC_ID));
        $purger = new FakeQueuedWorkPurger();
        $denials = new RecordingDenialRecorder();
        $delete = new DeleteDocument(
            new DocumentAccessGuard($documents, $denials),
            new FakeTransactionBoundary(),
            $purger,
            $documents,
        );

        try {
            ($delete)(new Actor('user-1', 'tenant-1'), self::DOC_ID);
            self::fail('Expected DocumentAccessDeniedException.');
        } catch (DocumentAccessDeniedException) {
        }

        self::assertSame([], $purger->purgings);
        self::assertCount(1, $denials->denials);
        self::assertNotNull($documents->findById(new \AegisThread\Domain\Tenant\TenantId('tenant-1'), self::DOC_ID), 'The document must survive a denied delete.');
    }

    private function document(string $tenantId, string $ownerUserId, string $documentId): Document
    {
        return new Document(
            id: $documentId,
            tenantId: $tenantId,
            ownerUserId: $ownerUserId,
            filename: 'a.txt',
            contentType: 'text/plain',
            sourceContent: 'content',
        );
    }
}
