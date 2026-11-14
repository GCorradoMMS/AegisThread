<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support\Fakes;

use AegisThread\Domain\Ai\EmbeddingGateway;
use AegisThread\Domain\Ai\EmbeddingRequest;
use AegisThread\Domain\Ai\EmbeddingResult;

/**
 * Deterministic gateway double for pipeline tests: every chunk gets a
 * pseudo-vector derived from the chunk text; the dimension is injectable
 * to drive the R18 fail-safe paths.
 */
final class ConfigurableEmbeddingGateway implements EmbeddingGateway
{
    public int $dimension = 1536;

    public ?\Throwable $throwable = null;

    /** @var list<EmbeddingRequest> */
    public array $requests = [];

    public function embed(EmbeddingRequest $request): EmbeddingResult
    {
        $this->requests[] = $request;

        if (null !== $this->throwable) {
            throw $this->throwable;
        }

        $values = [];

        for ($i = 0; $i < $this->dimension; ++$i) {
            $values[] = ((\crc32($request->text.':'.$i) % 2001) - 1000) / 1000;
        }

        return new EmbeddingResult($values);
    }
}
