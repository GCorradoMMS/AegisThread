<?php

declare(strict_types=1);

namespace AegisThread\Application\Configuration;

/**
 * Retry/backoff subsection of the configuration report's ingestion section
 * (ADR-0011 point 5): count, initial delay in milliseconds, multiplier.
 */
final readonly class RetrySubSection implements \JsonSerializable
{
    public function __construct(
        public readonly ?int $count,
        public readonly ?int $delayMs,
        public readonly ?float $multiplier,
    ) {
    }

    /**
     * @return array{count: int|null, delayMs: int|null, multiplier: float|null}
     */
    public function jsonSerialize(): array
    {
        return [
            'count' => $this->count,
            'delayMs' => $this->delayMs,
            'multiplier' => $this->multiplier,
        ];
    }
}
