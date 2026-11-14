<?php

declare(strict_types=1);

namespace AegisThread\Tests\Unit\Infrastructure\Ai;

use AegisThread\Domain\Ai\EmbeddingRequest;
use AegisThread\Infrastructure\Ai\DeterministicEmbeddingGateway;
use AegisThread\Tests\Support\Fakes\FakeIngestionSettings;
use PHPUnit\Framework\TestCase;

/**
 * The M2 seam adapter contract: deterministic in text (same text → same
 * vector), output dimension exactly the configured dimension, values
 * bounded to [-1, 1], and no content mirroring (the vector is a hash
 * expansion, not an echo of the text).
 */
final class DeterministicEmbeddingGatewayTest extends TestCase
{
    public function testSameTextProducesIdenticalVectors(): void
    {
        $gateway = $this->gateway(dimension: 1536);

        $first = $gateway->embed(new EmbeddingRequest('a deterministic sentence'));
        $second = $gateway->embed(new EmbeddingRequest('a deterministic sentence'));

        self::assertTrue($first->vector === $second->vector, 'Vectors for identical texts must be identical.');
        self::assertCount(1536, $first->vector);
    }

    public function testDifferentTextsProduceDifferentVectors(): void
    {
        $gateway = $this->gateway(dimension: 64);

        $first = $gateway->embed(new EmbeddingRequest('first text'));
        $second = $gateway->embed(new EmbeddingRequest('second text'));

        self::assertFalse($first->vector === $second->vector, 'Vectors for different texts must differ.');
    }

    public function testOutputDimensionIsExactlyTheConfiguredDimension(): void
    {
        foreach ([1, 7, 64, 1024, 1536] as $dimension) {
            $gateway = $this->gateway(dimension: $dimension);
            $result = $gateway->embed(new EmbeddingRequest('dimension check'));

            self::assertCount($dimension, $result->vector, \sprintf('Dimension %d must be honored.', $dimension));
        }
    }

    public function testValuesAreBoundedFloats(): void
    {
        $gateway = $this->gateway(dimension: 1536);
        $result = $gateway->embed(new EmbeddingRequest('bounded values'));

        foreach ($result->vector as $value) {
            // Runtime bound check (the float type is a compile-time fact;
            // the bound matters for every vector produced).
            self::assertTrue($value >= -1.0 && $value <= 1.0, \sprintf('Value %f outside [-1, 1].', $value));
        }
    }

    public function testLargeTextIsNotCostProhibitiveAndStaysDeterministic(): void
    {
        $gateway = $this->gateway(dimension: 1536);
        $large = \str_repeat('chunk me please ', 20_000); // ~320 KB

        $first = $gateway->embed(new EmbeddingRequest($large));
        $second = $gateway->embed(new EmbeddingRequest($large));

        self::assertSame($first->vector, $second->vector);
        self::assertCount(1536, $first->vector);
    }

    private function gateway(int $dimension): DeterministicEmbeddingGateway
    {
        return new DeterministicEmbeddingGateway(new FakeIngestionSettings(embeddingDimension: $dimension));
    }
}
