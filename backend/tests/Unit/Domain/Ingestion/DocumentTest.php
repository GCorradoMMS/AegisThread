<?php

declare(strict_types=1);

namespace AegisThread\Tests\Unit\Domain\Ingestion;

use AegisThread\Domain\Ingestion\Document;
use AegisThread\Domain\Ingestion\DocumentStatus;
use AegisThread\Domain\Ingestion\IngestionReasonCode;
use PHPUnit\Framework\TestCase;

final class DocumentTest extends TestCase
{
    public function testNewDocumentStartsPendingWithNoReason(): void
    {
        $document = $this->document();

        self::assertSame(DocumentStatus::Pending, $document->status());
        self::assertNull($document->reasonCode());
        self::assertNull($document->extractedText());
        self::assertSame(11, $document->sizeBytes());
    }

    public function testTransitionsToProcessingThenCompleted(): void
    {
        $document = $this->document();
        $processingAt = new \DateTimeImmutable('2026-11-01T10:00:00Z');
        $completedAt = new \DateTimeImmutable('2026-11-01T10:01:00Z');

        $document->markProcessing($processingAt);
        self::assertSame(DocumentStatus::Processing, $document->status());
        self::assertSame($processingAt, $document->updatedAt());

        $document->complete('extracted', $completedAt);
        self::assertSame(DocumentStatus::Completed, $document->status());
        self::assertNull($document->reasonCode());
        self::assertSame('extracted', $document->extractedText());
        self::assertSame($completedAt, $document->updatedAt());
    }

    public function testFailCarriesReasonCodeAndCompletingClearsIt(): void
    {
        $document = $this->document();
        $failedAt = new \DateTimeImmutable('2026-11-01T10:00:00Z');

        $document->fail(IngestionReasonCode::EmptyDocument, $failedAt);

        self::assertSame(DocumentStatus::Failed, $document->status());
        self::assertSame(IngestionReasonCode::EmptyDocument, $document->reasonCode());

        $document->complete('now fine', $failedAt->modify('+1 minute'));

        self::assertSame(DocumentStatus::Completed, $document->status());
        self::assertNull($document->reasonCode());
    }

    public function testRestoreWithoutContentKeepsTruthfulSize(): void
    {
        $createdAt = new \DateTimeImmutable('2026-11-01T09:00:00Z');

        $document = Document::restoreWithoutContent(
            'doc-1',
            'tenant-1',
            'user-1',
            'a.txt',
            'text/plain',
            5000000,
            DocumentStatus::Completed,
            null,
            'derived text',
            $createdAt,
            $createdAt,
        );

        self::assertSame('', $document->sourceContent(), 'Metadata-only instances carry no content.');
        self::assertSame(5000000, $document->sizeBytes(), 'sizeBytes must stay truthful without content.');
    }

    public function testRestorePreservesTimestampsAndState(): void
    {
        $createdAt = new \DateTimeImmutable('2026-11-01T09:00:00Z');
        $updatedAt = new \DateTimeImmutable('2026-11-01T09:30:00Z');

        $document = Document::restore(
            'doc-1',
            'tenant-1',
            'user-1',
            'a.txt',
            'text/plain',
            'content',
            DocumentStatus::Failed,
            IngestionReasonCode::MalformedDocument,
            null,
            $createdAt,
            $updatedAt,
        );

        self::assertSame($createdAt, $document->createdAt());
        self::assertSame($updatedAt, $document->updatedAt());
        self::assertSame(DocumentStatus::Failed, $document->status());
        self::assertSame(IngestionReasonCode::MalformedDocument, $document->reasonCode());
    }

    private function document(): Document
    {
        return new Document(
            id: 'doc-1',
            tenantId: 'tenant-1',
            ownerUserId: 'user-1',
            filename: 'a.txt',
            contentType: 'text/plain',
            sourceContent: 'hello bytes',
        );
    }
}
