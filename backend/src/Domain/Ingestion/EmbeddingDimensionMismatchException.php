<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

/**
 * Thrown when adapter output, configured dimension, and schema column
 * dimension disagree (R18 fail-safe). Carries dimensions and positions
 * only — never content.
 */
final class EmbeddingDimensionMismatchException extends IngestionDomainException
{
    public function __construct(int $adapterDimension, int $configuredDimension, int $schemaDimension)
    {
        parent::__construct(\sprintf(
            'embedding dimension mismatch: adapter=%d configured=%d schema=%d',
            $adapterDimension,
            $configuredDimension,
            $schemaDimension,
        ));
    }

    public function reasonCode(): IngestionReasonCode
    {
        return IngestionReasonCode::DimensionMismatch;
    }
}
