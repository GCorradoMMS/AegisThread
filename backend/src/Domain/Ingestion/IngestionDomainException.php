<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

/**
 * Base class for terminal, domain-classified ingestion failures (R5).
 *
 * Exception MESSAGES carry codes, positions, and sizes only — never
 * content excerpts (NF3).
 */
abstract class IngestionDomainException extends \RuntimeException
{
    /** The machine-readable reason code this failure maps to. */
    abstract public function reasonCode(): IngestionReasonCode;
}
