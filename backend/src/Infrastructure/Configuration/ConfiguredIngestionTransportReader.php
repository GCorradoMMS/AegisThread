<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Configuration;

use AegisThread\Application\Configuration\IngestionTransportReader;

/**
 * Container-parameter adapter for the IngestionTransportReader port (NF4).
 *
 * The parameters live in config/services.yaml and are consumed by
 * config/packages/messenger.yaml itself (failure_transport), so the report
 * and the messenger wiring share one source of truth; the async queue
 * tests verify the REAL transport behavior over the live rows.
 */
final class ConfiguredIngestionTransportReader implements IngestionTransportReader
{
    public function __construct(
        private readonly string $transportType,
        private readonly ?string $failureTransport,
    ) {
    }

    public function type(): string
    {
        return $this->transportType;
    }

    public function failureTransportEnabled(): bool
    {
        return null !== $this->failureTransport && '' !== $this->failureTransport;
    }
}
