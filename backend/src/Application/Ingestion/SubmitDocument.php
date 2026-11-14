<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

use AegisThread\Domain\Ingestion\Document;
use AegisThread\Domain\Ingestion\DocumentRepository;
use AegisThread\Domain\Ingestion\DocumentTextParser;

/**
 * Use case: accept a document submission (R1, R2, R6).
 *
 * Acceptance rules (in order): supported content type, non-empty body,
 * size within the operator-configured limit — each rejection is a defined
 * error (SubmissionRejectedException), never an echo of the content.
 *
 * The durable path is ONE transaction (ADR-0011): the document row (with
 * source content) and the queue task row commit together — the task exists
 * exactly when the document exists. The submission is acknowledged 202
 * with identifiers only.
 */
final class SubmitDocument
{
    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly DocumentTextParser $parser,
        private readonly IngestionSettings $settings,
        private readonly TransactionBoundary $transaction,
        private readonly ProcessDocumentDispatcher $dispatcher,
        private readonly IdGenerator $ids,
    ) {
    }

    public function __invoke(Actor $actor, string $filename, string $contentType, string $content): SubmitDocumentResult
    {
        // Stored content type: base type only (parameters stripped), lower
        // case, capped at the column width (VARCHAR(255)). An oversized or
        // parameter-bearing header must not fail the INSERT with a raw
        // length error — the 415 classification below is unaffected
        // (already base-type based).
        $contentType = self::normalizeContentType($contentType);

        if (!$this->isSupported($contentType, $this->parser->supportedContentTypes())) {
            throw new SubmissionRejectedException(SubmissionRejectionReason::UnsupportedContentType);
        }

        if ('' === $content) {
            throw new SubmissionRejectedException(SubmissionRejectionReason::EmptyBody);
        }

        if (\strlen($content) > $this->settings->maxDocumentBytes()) {
            throw new SubmissionRejectedException(SubmissionRejectionReason::DocumentTooLarge);
        }

        $document = new Document(
            id: $this->ids->generate(),
            tenantId: $actor->tenantId,
            ownerUserId: $actor->userId,
            filename: self::sanitizedFilename($filename),
            contentType: $contentType,
            sourceContent: $content,
        );

        $this->transaction->execute(function () use ($document): void {
            $this->documents->add($document);
            $this->dispatcher->dispatch(new Message\ProcessDocumentMessage(
                $document->id(),
                $document->tenantId(),
                $document->ownerUserId(),
            ));
        });

        return new SubmitDocumentResult($document->id(), $document->status()->value);
    }

    /**
     * @param list<string> $supported
     */
    private function isSupported(string $contentType, array $supported): bool
    {
        $baseType = \strtolower(\trim(\explode(';', $contentType, 2)[0]));

        return \in_array($baseType, $supported, true);
    }

    /**
     * The stored content type: base type only (parameters stripped), lower
     * case, capped at the schema column width — VARCHAR(255) counts
     * characters, so an oversized Content-Type header cannot fail the
     * INSERT with a raw length error.
     */
    private static function normalizeContentType(string $contentType): string
    {
        $baseType = \strtolower(\trim(\explode(';', $contentType, 2)[0]));

        return \mb_substr($baseType, 0, 255);
    }

    /**
     * The filename header is operator data of uncertain provenance: bytes
     * that are not valid UTF-8 cannot be stored in PostgreSQL TEXT at all
     * (raw insert error, not a defined rejection). Invalid or empty
     * encoding sanitizes to the same 'document' fallback the empty-name
     * branch uses — defined behavior, never a 500.
     */
    private static function sanitizedFilename(string $filename): string
    {
        $isStorable = '' !== \trim($filename) && 1 === \preg_match('//u', $filename);

        return $isStorable ? \mb_substr($filename, 0, 512) : 'document';
    }
}
