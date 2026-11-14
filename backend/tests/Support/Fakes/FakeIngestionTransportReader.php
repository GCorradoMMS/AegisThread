<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support\Fakes;

use AegisThread\Application\Configuration\IngestionTransportReader;

/**
 * Transport-shape reader double for the configuration report's ingestion
 * section (NF4).
 */
final class FakeIngestionTransportReader implements IngestionTransportReader
{
    public function __construct(
        private readonly string $type = 'doctrine',
        private readonly bool $failureTransportEnabled = true,
    ) {
    }

    public function type(): string
    {
        return $this->type;
    }

    public function failureTransportEnabled(): bool
    {
        return $this->failureTransportEnabled;
    }
}
