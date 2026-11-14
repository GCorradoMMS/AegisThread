<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Configuration;

use AegisThread\Application\Ingestion\IngestionSettings;

/**
 * Environment-driven ingestion settings (R7, R18, R1): every value is an
 * operator-configurable variable with a documented default, resolved by
 * the env processors in config/services.yaml — never a code constant.
 *
 * Values are validated at construction: an operator misconfiguration is a
 * boot-time failure with a clear cause, not silent runtime data.
 */
final class EnvIngestionSettings implements IngestionSettings
{
    public function __construct(
        private readonly int $maxDocumentBytes,
        private readonly int $embeddingDimension,
        private readonly int $retryCount,
        private readonly int $retryDelayMs,
        private readonly float $retryMultiplier,
    ) {
        if ($maxDocumentBytes < 1) {
            throw new \InvalidArgumentException('INGESTION_MAX_DOCUMENT_BYTES must be a positive number of bytes.');
        }

        if ($embeddingDimension < 1) {
            throw new \InvalidArgumentException('EMBEDDING_DIMENSION must be a positive dimension.');
        }

        if ($retryCount < 0) {
            throw new \InvalidArgumentException('INGESTION_RETRY_COUNT must be zero or positive.');
        }

        if ($retryDelayMs < 0) {
            throw new \InvalidArgumentException('INGESTION_RETRY_DELAY_MS must be zero or positive.');
        }

        if ($retryMultiplier <= 0.0) {
            throw new \InvalidArgumentException('INGESTION_RETRY_MULTIPLIER must be positive.');
        }
    }

    public function maxDocumentBytes(): int
    {
        return $this->maxDocumentBytes;
    }

    public function embeddingDimension(): int
    {
        return $this->embeddingDimension;
    }

    public function retryCount(): int
    {
        return $this->retryCount;
    }

    public function retryDelayMs(): int
    {
        return $this->retryDelayMs;
    }

    public function retryMultiplier(): float
    {
        return $this->retryMultiplier;
    }
}
