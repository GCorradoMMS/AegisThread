<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

/**
 * An embedding vector value object.
 *
 * The vector's dimension is whatever it was produced with; the pipeline
 * validates that this dimension equals the configured and the schema
 * dimension (R18 fail-safe) BEFORE any write happens.
 *
 * @param list<float> $values
 */
final readonly class EmbeddingVector
{
    /**
     * @param list<float> $values
     */
    public function __construct(
        private array $values,
    ) {
        if ([] === $values) {
            throw new \InvalidArgumentException('An embedding vector must have at least one dimension.');
        }
    }

    /** @return list<float> */
    public function values(): array
    {
        return $this->values;
    }

    public function dimension(): int
    {
        return \count($this->values);
    }

    public function equals(EmbeddingVector $other): bool
    {
        return $this->values === $other->values;
    }

    /**
     * The pgvector text representation: '[v1,v2,...]'.
     */
    public function toStorageLiteral(): string
    {
        return '['.\implode(',', $this->values).']';
    }
}
