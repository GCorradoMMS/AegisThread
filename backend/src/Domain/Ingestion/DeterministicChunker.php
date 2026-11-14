<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

/**
 * Fixed-size, overlap-free, character-based chunking — deterministic by
 * construction: the same text always yields the same chunk sequence.
 *
 * 20 000 characters per chunk keeps a 50 MB document at ~2 500 chunks so
 * the embedding and storage steps stay inside the worker memory budget
 * while remaining plain, reviewable arithmetic.
 *
 * mb-safe: slicing operates on Unicode code points, so chunk texts are
 * always valid UTF-8 when the input is.
 */
final class DeterministicChunker implements Chunker
{
    public const CHUNK_SIZE = 20000;

    public function chunk(string $text): array
    {
        if ('' === $text) {
            return [];
        }

        $length = \mb_strlen($text, 'UTF-8');
        $chunks = [];

        for ($offset = 0; $offset < $length; $offset += self::CHUNK_SIZE) {
            $slice = \mb_substr($text, $offset, self::CHUNK_SIZE, 'UTF-8');

            if ('' !== $slice) {
                $chunks[] = $slice;
            }
        }

        return $chunks;
    }
}
