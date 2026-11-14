<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Persistence\Doctrine;

use AegisThread\Application\Ingestion\DenialRecorder;
use AegisThread\Domain\Access\AccessDenialRepository;
use AegisThread\Domain\Access\AccessPolicy;

/**
 * Doctrine adapter for the DenialRecorder port (R14): generates the record
 * identity, stamps the decision ('deny') and the timestamp, and persists —
 * identifiers and references only, never content (NF3).
 */
final class DoctrineDenialRecorder implements DenialRecorder
{
    public function __construct(
        private readonly AccessDenialRepository $denials,
        private readonly AccessDenialFactory $factory,
    ) {
    }

    public function record(
        ?string $tenantId,
        ?string $actorUserId,
        string $objectType,
        string $objectId,
        string $action,
    ): void {
        $this->denials->add($this->factory->create(
            tenantId: $tenantId,
            actorUserId: $actorUserId,
            objectType: $objectType,
            objectId: $objectId,
            action: $action,
            decision: AccessPolicy::DECISION_DENY,
            occurredAt: new \DateTimeImmutable(),
        ));
    }
}
