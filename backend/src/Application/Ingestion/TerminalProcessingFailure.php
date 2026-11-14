<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

use AegisThread\Domain\Ingestion\IngestionReasonCode;

/**
 * A terminal, domain-classified pipeline failure has been PERSISTED
 * (status=failed + reason code) and the task is re-signalled so the
 * transport retries it into the failure transport (R5, R8).
 *
 * Messages carry codes and identifiers only — never content (NF3).
 */
final class TerminalProcessingFailure extends \RuntimeException
{
    public function __construct(IngestionReasonCode $reasonCode)
    {
        parent::__construct(\sprintf(
            'ingestion failed terminally: %s',
            $reasonCode->value,
        ));
    }
}
