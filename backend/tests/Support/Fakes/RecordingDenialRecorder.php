<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support\Fakes;

use AegisThread\Application\Ingestion\DenialRecorder;

/**
 * Records denial tuples exactly as the port receives them (R14).
 */
final class RecordingDenialRecorder implements DenialRecorder
{
    /** @var list<array{tenantId: string|null, actorUserId: string|null, objectType: string, objectId: string, action: string}> */
    public array $denials = [];

    public function record(
        ?string $tenantId,
        ?string $actorUserId,
        string $objectType,
        string $objectId,
        string $action,
    ): void {
        $this->denials[] = [
            'tenantId' => $tenantId,
            'actorUserId' => $actorUserId,
            'objectType' => $objectType,
            'objectId' => $objectId,
            'action' => $action,
        ];
    }
}
