<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support\Fakes;

use AegisThread\Application\Ingestion\IngestionSettings;

final class FakeIngestionSettings implements IngestionSettings
{
    public function __construct(
        private readonly int $maxDocumentBytes = 52428800,
        private readonly int $embeddingDimension = 1536,
        private readonly int $retryCount = 3,
        private readonly int $retryDelayMs = 60000,
        private readonly float $retryMultiplier = 2.0,
    ) {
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
