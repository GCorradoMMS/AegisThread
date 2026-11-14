<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

/**
 * The closed set of document ingestion states (R2, R5). The database CHECK
 * constraint enumerates exactly these values; the enum is the single
 * source of the set in code.
 */
enum DocumentStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Failed = 'failed';
}
