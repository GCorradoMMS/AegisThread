<?php

declare(strict_types=1);

namespace AegisThread\Tests\Unit\Domain\Ingestion;

use AegisThread\Domain\Ingestion\EmbeddingVector;
use PHPUnit\Framework\TestCase;

final class EmbeddingVectorTest extends TestCase
{
    public function testDimensionIsTheValueCount(): void
    {
        $vector = new EmbeddingVector([0.1, 0.2, 0.3]);

        self::assertSame(3, $vector->dimension());
        self::assertSame([0.1, 0.2, 0.3], $vector->values());
    }

    public function testEmptyVectorIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new EmbeddingVector([]);
    }

    public function testEqualityIsValueBased(): void
    {
        $a = new EmbeddingVector([1.0, 2.0]);
        $b = new EmbeddingVector([1.0, 2.0]);
        $c = new EmbeddingVector([2.0, 1.0]);

        self::assertTrue($a->equals($b));
        self::assertFalse($a->equals($c));
    }

    public function testStorageLiteralIsPgvectorTextForm(): void
    {
        $vector = new EmbeddingVector([1.5, -2.0, 0.0]);

        self::assertSame('[1.5,-2,0]', $vector->toStorageLiteral());
    }
}
