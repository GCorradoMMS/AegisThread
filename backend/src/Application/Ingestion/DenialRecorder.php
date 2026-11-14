<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * Persists denial records (R14). Implementations generate the record
 * identity and stamp the decision ('deny') and the timestamp.
 *
 * NF3: the record carries identifiers/references only — nothing this
 * signature accepts could smuggle content in.
 */
interface DenialRecorder
{
    public function record(
        ?string $tenantId,
        ?string $actorUserId,
        string $objectType,
        string $objectId,
        string $action,
    ): void;
}
