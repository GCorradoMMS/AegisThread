<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * Reads the dimension the live schema's embedding column was created with
 * (R18 fail-safe third party: adapter output == configuration == schema).
 *
 * Implemented in Infrastructure\Configuration (DbalEmbeddingSchemaDimensionReader).
 *
 * @throws EmbeddingSchemaUnknownException when the column or its dimension
 *                                         cannot be determined
 */
interface EmbeddingSchemaReader
{
    /**
     * @throws EmbeddingSchemaUnknownException
     */
    public function dimension(): int;
}
