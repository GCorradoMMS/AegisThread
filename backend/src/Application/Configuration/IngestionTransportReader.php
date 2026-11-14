<?php

declare(strict_types=1);

namespace AegisThread\Application\Configuration;

/**
 * Reads the configured asynchronous-processing transport shape (NF4: the
 * configuration report states the transport as configured — behavior is
 * verified separately by the queue tests over the live transport).
 *
 * Implemented in Infrastructure\Configuration (container-parameter
 * adapter sharing its parameters with config/packages/messenger.yaml).
 */
interface IngestionTransportReader
{
    /** The configured async transport type, e.g. 'doctrine'. */
    public function type(): string;

    /** Whether a failure transport is configured for exhausted retries. */
    public function failureTransportEnabled(): bool;
}
