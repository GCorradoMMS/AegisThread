<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * The embedding schema dimension could not be determined (column missing,
 * database unreachable, migrations pending). A dimension-unknown schema
 * cannot be validated — ingestion fails safe.
 */
final class EmbeddingSchemaUnknownException extends \RuntimeException
{
    public function __construct(string $detail = 'unknown')
    {
        parent::__construct(\sprintf('embedding schema dimension unreadable: %s', $detail));
    }
}
