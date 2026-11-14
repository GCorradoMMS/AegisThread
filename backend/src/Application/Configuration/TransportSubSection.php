<?php

declare(strict_types=1);

namespace AegisThread\Application\Configuration;

/**
 * Transport subsection of the configuration report's ingestion section
 * (ADR-0011): the async transport type and whether a failure transport
 * receives exhausted retries.
 */
final readonly class TransportSubSection implements \JsonSerializable
{
    public function __construct(
        public readonly ?string $type,
        public readonly ?bool $failureTransport,
    ) {
    }

    /**
     * @return array{type: string|null, failureTransport: bool|null}
     */
    public function jsonSerialize(): array
    {
        return [
            'type' => $this->type,
            'failureTransport' => $this->failureTransport,
        ];
    }
}
