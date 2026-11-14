<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Persistence\Doctrine\Type;

use AegisThread\Domain\Ingestion\EmbeddingVector;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * DBAL type for the pgvector `vector` column (ADR-0012).
 *
 * Registered in config/packages/doctrine.yaml under dbal.types as 'vector'.
 * The database DDL itself is migration-authored (vector(1536), HNSW index);
 * getSQLDeclaration exists for schema-tool completeness only — the migration
 * set is the schema authority (ADR-0002: PostgreSQL source of truth).
 *
 * Database value form: the pgvector text literal '[v1,v2,...]' (exactly what
 * EmbeddingVector::toStorageLiteral() emits). PHP value form: the
 * EmbeddingVector domain value object. Domain types may flow through this
 * adapter — the dependency points inward.
 */
final class VectorType extends Type
{
    public const NAME = 'vector';

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        $dimension = $column['dimension'] ?? null;

        return \is_int($dimension) && $dimension > 0
            ? \sprintf('VECTOR(%d)', $dimension)
            : 'VECTOR';
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof EmbeddingVector) {
            return $value->toStorageLiteral();
        }

        // Already a literal (raw-SQL paths bind strings) — pass through.
        // Anything else is a binding bug: loud failure, not silent data.
        \assert(\is_string($value));

        return $value;
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?EmbeddingVector
    {
        if (null === $value || $value instanceof EmbeddingVector) {
            return $value;
        }

        \assert(\is_string($value));

        return self::parseLiteral($value);
    }

    /**
     * Parses a pgvector text literal ('[v1,v2,...]') into the domain value
     * object. Malformed literals never surface as silent data: they throw.
     *
     * @throws \InvalidArgumentException when the literal is not parseable
     */
    public static function parseLiteral(string $literal): EmbeddingVector
    {
        $trimmed = \trim($literal);

        if (\strlen($trimmed) < 2 || '[' !== $trimmed[0] || ']' !== $trimmed[-1]) {
            throw new \InvalidArgumentException('embedding literal is not a pgvector text literal');
        }

        $inner = \substr($trimmed, 1, -1);

        if ('' === trim($inner)) {
            throw new \InvalidArgumentException('embedding literal carries zero dimensions');
        }

        $values = [];

        foreach (\explode(',', $inner) as $part) {
            $candidate = \trim($part);

            if (!\is_numeric($candidate)) {
                throw new \InvalidArgumentException('embedding literal carries a non-numeric component');
            }

            $float = (float) $candidate;

            if (!\is_finite($float)) {
                throw new \InvalidArgumentException('embedding literal carries a non-finite component');
            }

            $values[] = $float;
        }

        return new EmbeddingVector($values);
    }
}
