<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

use AegisThread\Domain\Ai\EmbeddingGateway;
use AegisThread\Domain\Ai\EmbeddingRequest;
use AegisThread\Domain\Ingestion\Chunker;
use AegisThread\Domain\Ingestion\DocumentChunk;
use AegisThread\Domain\Ingestion\DocumentChunkRepository;
use AegisThread\Domain\Ingestion\DocumentRepository;
use AegisThread\Domain\Ingestion\DocumentStatus;
use AegisThread\Domain\Ingestion\DocumentTextParser;
use AegisThread\Domain\Ingestion\EmbeddingDimensionMismatchException;
use AegisThread\Domain\Ingestion\EmbeddingVector;
use AegisThread\Domain\Ingestion\EmptyDocumentException;
use AegisThread\Domain\Ingestion\IngestionDomainException;
use AegisThread\Domain\Tenant\TenantId;

/**
 * The parse → chunk → embed → store pipeline, shared by the worker use
 * case and the rebuild path (R17: the rebuild runs the SAME pipeline).
 *
 * Embedding validation (R18 fail-safe) happens BEFORE any write: adapter
 * output, configured dimension, and live schema dimension must agree for
 * EVERY chunk, otherwise the terminal DIMENSION_MISMATCH failure flies and
 * nothing was written.
 *
 * The final store is ONE transaction (wipe + insert chunks + document
 * state), so a redelivery either leaves the previous state fully intact or
 * replaces it fully — no partial artifacts (R9).
 */
final class ArtifactPipeline
{
    public function __construct(
        private readonly DocumentTextParser $parser,
        private readonly Chunker $chunker,
        private readonly EmbeddingGateway $embeddings,
        private readonly IngestionSettings $settings,
        private readonly EmbeddingSchemaReader $schemaReader,
        private readonly TransactionBoundary $transaction,
        private readonly DocumentRepository $documents,
        private readonly DocumentChunkRepository $chunks,
        private readonly IdGenerator $ids,
    ) {
    }

    /**
     * Runs the pipeline for one document's loaded content and commits the
     * completed state + chunk artifacts in one transaction.
     *
     * @param string $content the authoritative source bytes (worker: loaded
     *                        fresh from the content store)
     *
     * @throws IngestionDomainException terminal, domain-classified failures
     *                                  (nothing has been written)
     */
    public function run(TenantId $tenantId, string $documentId, string $content, string $contentType): string
    {
        $extractedText = $this->parser->parse($content, $contentType);

        $chunkTexts = $this->chunker->chunk($extractedText);

        if ([] === $chunkTexts) {
            throw new EmptyDocumentException();
        }

        $configuredDimension = $this->settings->embeddingDimension();
        $schemaDimension = $this->schemaReader->dimension();

        $chunks = [];
        foreach ($chunkTexts as $position => $chunkText) {
            $result = $this->embeddings->embed(new EmbeddingRequest($chunkText));
            $vector = new EmbeddingVector($result->vector);

            if ($vector->dimension() !== $configuredDimension || $configuredDimension !== $schemaDimension) {
                throw new EmbeddingDimensionMismatchException($vector->dimension(), $configuredDimension, $schemaDimension);
            }

            $chunks[] = new DocumentChunk(
                id: $this->ids->generate(),
                tenantId: $tenantId->value(),
                documentId: $documentId,
                position: $position,
                text: $chunkText,
                embedding: $vector,
            );
        }

        $this->transaction->execute(function () use ($tenantId, $documentId, $chunks, $extractedText): void {
            $now = new \DateTimeImmutable();
            $this->chunks->replaceForDocument($tenantId, $documentId, $chunks);
            $this->documents->updateStatus(
                $tenantId,
                $documentId,
                DocumentStatus::Completed,
                null,
                $extractedText,
                $now,
            );
        });

        return $extractedText;
    }
}
