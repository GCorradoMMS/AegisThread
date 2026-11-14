<?php

declare(strict_types=1);

namespace AegisThread\Tests\Unit\Application\Ingestion;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\DocumentAccessDeniedException;
use AegisThread\Application\Ingestion\DocumentAccessGuard;
use AegisThread\Application\Ingestion\GetDocumentArtifacts;
use AegisThread\Application\Ingestion\ListOwnedDocuments;
use AegisThread\Domain\Ingestion\Document;
use AegisThread\Domain\Ingestion\DocumentChunk;
use AegisThread\Domain\Ingestion\EmbeddingVector;
use AegisThread\Domain\Tenant\TenantId;
use AegisThread\Tests\Support\Fakes\FakeDocumentChunkRepository;
use AegisThread\Tests\Support\Fakes\FakeDocumentRepository;
use AegisThread\Tests\Support\Fakes\RecordingDenialRecorder;
use PHPUnit\Framework\TestCase;

final class ListAndArtifactsTest extends TestCase
{
    private const DOC_1 = 'd2000000-0000-4000-8000-0000000000d1';

    private const DOC_2 = 'd2000000-0000-4000-8000-0000000000d2';

    private const DOC_3 = 'd2000000-0000-4000-8000-0000000000d3';

    public function testListReturnsOnlyTheActorOwnDocumentsWithinTheTenant(): void
    {
        $documents = new FakeDocumentRepository();
        $documents->add($this->document('tenant-1', 'user-1', self::DOC_1));
        $documents->add($this->document('tenant-1', 'user-2', self::DOC_2));
        $documents->add($this->document('tenant-2', 'user-1', self::DOC_3));

        $list = new ListOwnedDocuments($documents, new DocumentAccessGuard($documents, new RecordingDenialRecorder()));

        $summaries = $list(new Actor('user-1', 'tenant-1'));

        self::assertCount(1, $summaries, 'User-only visibility: own documents, own tenant (R13).');
        self::assertSame(self::DOC_1, $summaries[0]->documentId);
    }

    public function testListWithUnresolvedActorDeniesWithCollectionReference(): void
    {
        $documents = new FakeDocumentRepository();
        $denials = new RecordingDenialRecorder();
        $list = new ListOwnedDocuments($documents, new DocumentAccessGuard($documents, $denials));

        try {
            $list(null);
            self::fail('Expected DocumentAccessDeniedException.');
        } catch (DocumentAccessDeniedException) {
        }

        self::assertCount(1, $denials->denials);
        self::assertSame('00000000-0000-0000-0000-000000000000', $denials->denials[0]['objectId']);
        self::assertSame('document.list', $denials->denials[0]['action']);
    }

    public function testArtifactsViewCarriesChunkPositionsTextsAndDimensionCounts(): void
    {
        $documents = new FakeDocumentRepository();
        $documents->add($this->document('tenant-1', 'user-1', self::DOC_1, extractedText: 'extracted body'));
        $chunks = new FakeDocumentChunkRepository();
        $tenantId = new TenantId('tenant-1');
        $chunks->replaceForDocument($tenantId, self::DOC_1, [
            new DocumentChunk('c1', 'tenant-1', self::DOC_1, 0, 'first', new EmbeddingVector([0.1, 0.2])),
            new DocumentChunk('c2', 'tenant-1', self::DOC_1, 1, 'second', null),
        ]);

        $artifacts = new GetDocumentArtifacts(
            new DocumentAccessGuard($documents, new RecordingDenialRecorder()),
            $chunks,
        );

        $view = ($artifacts)(new Actor('user-1', 'tenant-1'), self::DOC_1);

        self::assertSame(self::DOC_1, $view->documentId);
        self::assertSame('extracted body', $view->extractedText);
        self::assertCount(2, $view->chunks);
        self::assertSame(0, $view->chunks[0]->position);
        self::assertSame('first', $view->chunks[0]->text);
        self::assertSame(2, $view->chunks[0]->embeddingDimensions, 'The dimension count proves the embedding without shipping the vector.');
        self::assertNull($view->chunks[1]->embeddingDimensions);
    }

    public function testArtifactsDenyForCrossUser(): void
    {
        $documents = new FakeDocumentRepository();
        $documents->add($this->document('tenant-1', 'user-2', self::DOC_1));
        $denials = new RecordingDenialRecorder();
        $artifacts = new GetDocumentArtifacts(
            new DocumentAccessGuard($documents, $denials),
            new FakeDocumentChunkRepository(),
        );

        $this->expectException(DocumentAccessDeniedException::class);

        ($artifacts)(new Actor('user-1', 'tenant-1'), self::DOC_1);
    }

    private function document(
        string $tenantId,
        string $ownerUserId,
        string $documentId,
        ?string $extractedText = null,
    ): Document {
        return new Document(
            id: $documentId,
            tenantId: $tenantId,
            ownerUserId: $ownerUserId,
            filename: 'a.txt',
            contentType: 'text/plain',
            sourceContent: 'content',
            extractedText: $extractedText,
        );
    }
}
