<?php

declare(strict_types=1);

namespace AegisThread\Tests\Unit\Infrastructure\Configuration;

use AegisThread\Application\Ingestion\EmbeddingSchemaUnknownException;
use AegisThread\Infrastructure\Configuration\DbalEmbeddingSchemaDimensionReader;
use PHPUnit\Framework\TestCase;

/**
 * The formatted-type parser behind the schema-dimension reader: only a
 * positively dimensioned vector column parses — everything else fails safe
 * with the explicit unknown exception (R18).
 */
final class DbalEmbeddingSchemaDimensionReaderTest extends TestCase
{
    public function testParsesADimensionedVectorColumn(): void
    {
        self::assertSame(1536, DbalEmbeddingSchemaDimensionReader::parseDimension('vector(1536)'));
        self::assertSame(1, DbalEmbeddingSchemaDimensionReader::parseDimension('vector(1)'));
        self::assertSame(20000, DbalEmbeddingSchemaDimensionReader::parseDimension('vector(20000)'));
    }

    public function testToleratesSurroundingWhitespace(): void
    {
        self::assertSame(1536, DbalEmbeddingSchemaDimensionReader::parseDimension(" vector(1536)\n"));
    }

    public function testUndimensionedVectorColumnIsUnknown(): void
    {
        $this->expectException(EmbeddingSchemaUnknownException::class);
        $this->expectExceptionMessage('vector');

        DbalEmbeddingSchemaDimensionReader::parseDimension('vector');
    }

    public function testNonVectorColumnsAreUnknown(): void
    {
        $rejected = [];

        foreach (['text', 'integer', 'bytea', 'vector()', 'vector(0)', 'vector(-3)', ''] as $formattedType) {
            try {
                DbalEmbeddingSchemaDimensionReader::parseDimension($formattedType);

                self::fail(\sprintf('"%s" must not parse.', $formattedType));
            } catch (EmbeddingSchemaUnknownException) {
                $rejected[] = $formattedType; // Expected for every entry.
            }
        }

        // Compare against a non-statically-computable expected list: the
        // rejection set stays a runtime guarantee.
        $expected = \array_map('trim', \explode(',', "text,\ninteger,\nbytea,\nvector(),\nvector(0),\nvector(-3),\n"));
        self::assertSame($expected, $rejected, 'Every non-vector formatted type must be rejected.');
    }

    public function testDimensionedButHugeVectorParsesAsItsExactDimension(): void
    {
        self::assertSame(16000, DbalEmbeddingSchemaDimensionReader::parseDimension('vector(16000)'));
    }
}
