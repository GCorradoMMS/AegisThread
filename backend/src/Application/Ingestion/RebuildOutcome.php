<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * One entry of a rebuild run's report: what was rebuilt and an extract of
 * observable size — never content.
 */
final readonly class RebuildOutcome
{
    public const RESULT_REBUILT = 'rebuilt';

    public const RESULT_CONTENT_ABSENT = 'content-absent';

    public const RESULT_FAILED = 'failed';

    public function __construct(
        public readonly string $documentId,
        public readonly ?int $extractedTextLength,
        public readonly string $result,
    ) {
    }

    /**
     * True when this outcome reports a failed rebuild attempt ('failed'
     * or 'failed:<reason code>'). The command maps any failure to a
     * non-zero exit without aborting the remaining documents.
     */
    public function isFailure(): bool
    {
        return self::RESULT_FAILED === $this->result
            || \str_starts_with($this->result, self::RESULT_FAILED.':');
    }
}
