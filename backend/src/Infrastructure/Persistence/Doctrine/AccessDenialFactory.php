<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Persistence\Doctrine;

use AegisThread\Domain\Access\AccessDenial;
use AegisThread\Domain\Access\AccessPolicy;
use Symfony\Component\Uid\Uuid;

/**
 * Assigns identity outside the domain and constructs AccessDenial records.
 *
 * The Symfony import lives here, in Infrastructure, on purpose: the domain
 * stays framework-free (purity boundary).
 */
final class AccessDenialFactory
{
    public function create(
        ?string $tenantId,
        ?string $actorUserId,
        string $objectType,
        string $objectId,
        string $action,
        string $decision = AccessPolicy::DECISION_DENY,
        ?\DateTimeImmutable $occurredAt = null,
    ): AccessDenial {
        return new AccessDenial(
            id: Uuid::v7()->toRfc4122(),
            tenantId: $tenantId,
            actorUserId: $actorUserId,
            objectType: $objectType,
            objectId: $objectId,
            action: $action,
            decision: $decision,
            occurredAt: $occurredAt ?? new \DateTimeImmutable(),
        );
    }
}
