<?php

declare(strict_types=1);

namespace AegisThread\Tests\Unit\Domain\Ingestion;

use AegisThread\Domain\Ingestion\DeterministicChunker;
use PHPUnit\Framework\TestCase;

final class DeterministicChunkerTest extends TestCase
{
    public function testEmptyTextYieldsZeroChunks(): void
    {
        self::assertSame([], (new DeterministicChunker())->chunk(''));
    }

    public function testShortTextYieldsOneChunkEqualToInput(): void
    {
        $chunker = new DeterministicChunker();

        self::assertSame(['hello world'], $chunker->chunk('hello world'));
    }

    public function testChunkingIsDeterministicAcrossRuns(): void
    {
        $chunker = new DeterministicChunker();
        $text = \str_repeat('abc123 ', 5000);

        self::assertSame($chunker->chunk($text), $chunker->chunk($text), 'Redelivery (R9) and rebuild (R17) require identical chunk sequences.');
    }

    public function testLargeTextSplitsAtTheFixedSizeWithNoOverlap(): void
    {
        $chunker = new DeterministicChunker();
        $text = \str_repeat('x', DeterministicChunker::CHUNK_SIZE * 2 + 5);

        $chunks = $chunker->chunk($text);

        self::assertCount(3, $chunks);
        self::assertSame(DeterministicChunker::CHUNK_SIZE, \mb_strlen($chunks[0]));
        self::assertSame(DeterministicChunker::CHUNK_SIZE, \mb_strlen($chunks[1]));
        self::assertSame(5, \mb_strlen($chunks[2]));

        // No overlap, no loss: concatenation reproduces the input.
        self::assertSame($text, \implode('', $chunks));
    }

    public function testExactlySizedTextDoesNotProduceATrailingEmptyChunk(): void
    {
        $chunker = new DeterministicChunker();
        $text = \str_repeat('y', DeterministicChunker::CHUNK_SIZE);

        self::assertCount(1, $chunker->chunk($text));
    }

    public function testMultibyteCharactersAreNotSplit(): void
    {
        $chunker = new DeterministicChunker();
        // 2-byte characters; the last chunk boundary must not cut one.
        $text = \str_repeat('ä', 5);

        foreach ($chunker->chunk($text) as $chunk) {
            self::assertTrue(1 === \preg_match('//u', $chunk), 'Every chunk must stay valid UTF-8.');
        }
    }
}
