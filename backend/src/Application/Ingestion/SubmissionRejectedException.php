<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * A submission the acceptance rules rejected (R1). The reason selects the
 * defined HTTP error; the message stays static — content never echoes.
 */
final class SubmissionRejectedException extends \RuntimeException
{
    public function __construct(
        public readonly SubmissionRejectionReason $reason,
    ) {
        parent::__construct(\sprintf('submission rejected: %s', $reason->value));
    }
}
