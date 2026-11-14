<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support\Fakes;

use AegisThread\Application\Ingestion\EmbeddingSchemaReader;
use AegisThread\Application\Ingestion\EmbeddingSchemaUnknownException;

final class StubEmbeddingSchemaReader implements EmbeddingSchemaReader
{
    public function __construct(
        private readonly ?int $dimension = 1536,
        private readonly ?EmbeddingSchemaUnknownException $throwable = null,
    ) {
    }

    public function dimension(): int
    {
        if (null !== $this->throwable) {
            throw $this->throwable;
        }

        return $this->dimension ?? throw new EmbeddingSchemaUnknownException('stub has no dimension');
    }
}
