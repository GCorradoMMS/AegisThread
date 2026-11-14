<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Configuration;

use AegisThread\Application\Ingestion\EmbeddingSchemaReader;
use AegisThread\Application\Ingestion\EmbeddingSchemaUnknownException;
use Doctrine\DBAL\Connection;

/**
 * Reads the dimension the LIVE schema's embedding column was created with
 * (R18: configuration must equal schema).
 *
 * Mechanism: PostgreSQL catalogs. information_schema.columns identifies the
 * column but carries no typmod for extension types, so the dimension comes
 * from pg_attribute's formatted type ('vector(1536)' → 1536). Absent
 * column, non-vector type, or an unparseable formatted type is a hard,
 * explicit unknown — never a guessed default (fail-safe, R18).
 */
final class DbalEmbeddingSchemaDimensionReader implements EmbeddingSchemaReader
{
    private const FORMATTED_TYPE_QUERY =
        "SELECT format_type(a.atttypid, a.atttypmod)
         FROM pg_attribute a
         JOIN pg_class c ON c.oid = a.attrelid
         WHERE c.relname = 'document_chunks'
           AND a.attname = 'embedding'
           AND a.attnum > 0
           AND NOT a.attisdropped";

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function dimension(): int
    {
        try {
            $formattedType = $this->connection->fetchOne(self::FORMATTED_TYPE_QUERY);
        } catch (\Throwable) {
            // NF3: the DBAL failure text is deliberately not embedded —
            // the reason code is the classification, the message stays
            // static.
            throw new EmbeddingSchemaUnknownException('the embedding schema dimension could not be read from the database catalogs');
        }

        if (false === $formattedType || !\is_string($formattedType)) {
            throw new EmbeddingSchemaUnknownException('the document_chunks.embedding column does not exist in the live schema');
        }

        return self::parseDimension($formattedType);
    }

    /**
     * 'vector(1536)' → 1536. Anything else is unknown — explicit throw.
     *
     * @throws EmbeddingSchemaUnknownException
     */
    public static function parseDimension(string $formattedType): int
    {
        if (1 === \preg_match('/^vector\((\d+)\)$/', \trim($formattedType), $matches)) {
            $dimension = (int) $matches[1];

            if ($dimension > 0) {
                return $dimension;
            }
        }

        throw new EmbeddingSchemaUnknownException(\sprintf('the embedding column is not a dimensioned vector column (formatted type: %s)', $formattedType));
    }
}
