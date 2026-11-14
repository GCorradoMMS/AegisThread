<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

use AegisThread\Domain\Ingestion\IngestionReasonCode;

/**
 * Observable outcome of one ProcessDocument run — the worker adapter logs
 * it; the use case stays framework-free.
 */
final readonly class ProcessDocumentOutcome
{
    private const PROCESSED = 'processed';
    private const SKIPPED_ABSENT = 'skipped_absent';
    private const SKIPPED_TERMINAL = 'skipped_terminal';
    private const FAILED_TERMINAL = 'failed_terminal';

    public function __construct(
        public readonly string $outcome,
        public readonly ?IngestionReasonCode $reasonCode = null,
    ) {
    }

    public static function processed(): self
    {
        return new self(self::PROCESSED);
    }

    public static function skippedAbsent(): self
    {
        return new self(self::SKIPPED_ABSENT);
    }

    public static function skippedTerminal(): self
    {
        return new self(self::SKIPPED_TERMINAL);
    }

    public static function failedTerminal(IngestionReasonCode $reasonCode): self
    {
        return new self(self::FAILED_TERMINAL, $reasonCode);
    }

    public function isProcessed(): bool
    {
        return self::PROCESSED === $this->outcome;
    }
}
