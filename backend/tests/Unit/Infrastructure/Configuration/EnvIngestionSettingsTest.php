<?php

declare(strict_types=1);

namespace AegisThread\Tests\Unit\Infrastructure\Configuration;

use AegisThread\Infrastructure\Configuration\EnvIngestionSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Operator misconfiguration is a boot-time failure with a clear cause
 * (R7, R18): every variable rejects zero/negative values by naming the
 * offending environment variable — never silent runtime data.
 */
final class EnvIngestionSettingsTest extends TestCase
{
    public function testDocumentedDefaultsResolve(): void
    {
        $settings = new EnvIngestionSettings(
            maxDocumentBytes: 52428800,
            embeddingDimension: 1536,
            retryCount: 3,
            retryDelayMs: 60000,
            retryMultiplier: 2.0,
        );

        self::assertSame(52428800, $settings->maxDocumentBytes());
        self::assertSame(1536, $settings->embeddingDimension());
        self::assertSame(3, $settings->retryCount());
        self::assertSame(60000, $settings->retryDelayMs());
        self::assertSame(2.0, $settings->retryMultiplier());
    }

    /**
     * @param array{maxDocumentBytes?: int, embeddingDimension?: int, retryCount?: int, retryDelayMs?: int, retryMultiplier?: float|int} $overrides
     */
    #[DataProvider('invalidValueProvider')]
    public function testInvalidValuesAreRejectedNamingTheVariable(array $overrides, string $expectedVariableName): void
    {
        $values = [
            'maxDocumentBytes' => 52428800,
            'embeddingDimension' => 1536,
            'retryCount' => 3,
            'retryDelayMs' => 60000,
            'retryMultiplier' => 2.0,
            ...$overrides,
        ];

        try {
            new EnvIngestionSettings(...$values);
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString($expectedVariableName, $e->getMessage(), 'The failure names the offending environment variable.');
        }
    }

    /**
     * @return iterable<string, array{array<string, int|float>, string}>
     */
    public static function invalidValueProvider(): iterable
    {
        yield 'zero max bytes' => [['maxDocumentBytes' => 0], 'INGESTION_MAX_DOCUMENT_BYTES'];
        yield 'negative max bytes' => [['maxDocumentBytes' => -1], 'INGESTION_MAX_DOCUMENT_BYTES'];
        yield 'zero dimension' => [['embeddingDimension' => 0], 'EMBEDDING_DIMENSION'];
        yield 'negative dimension' => [['embeddingDimension' => -8], 'EMBEDDING_DIMENSION'];
        yield 'negative retry count' => [['retryCount' => -1], 'INGESTION_RETRY_COUNT'];
        yield 'negative retry delay' => [['retryDelayMs' => -1], 'INGESTION_RETRY_DELAY_MS'];
        yield 'zero multiplier' => [['retryMultiplier' => 0.0], 'INGESTION_RETRY_MULTIPLIER'];
        yield 'negative multiplier' => [['retryMultiplier' => -2.0], 'INGESTION_RETRY_MULTIPLIER'];
    }

    /**
     * Boundary values that ARE legal: zero retries (one attempt) and zero
     * delay are valid configurations.
     */
    public function testZeroRetryCountAndDelayAreLegal(): void
    {
        $settings = new EnvIngestionSettings(
            maxDocumentBytes: 1,
            embeddingDimension: 1,
            retryCount: 0,
            retryDelayMs: 0,
            retryMultiplier: 1.0,
        );

        self::assertSame(0, $settings->retryCount());
        self::assertSame(0, $settings->retryDelayMs());
    }
}
