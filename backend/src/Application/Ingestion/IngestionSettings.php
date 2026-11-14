<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * Ingestion configuration the application reads (R7, R18, R1): every
 * value is operator-configurable via environment variables with
 * documented defaults — never code constants.
 */
interface IngestionSettings
{
    /** The operator-configured submission size limit in bytes (R1). */
    public function maxDocumentBytes(): int;

    /** The configured embedding dimension (R18). */
    public function embeddingDimension(): int;

    public function retryCount(): int;

    public function retryDelayMs(): int;

    public function retryMultiplier(): float;
}
