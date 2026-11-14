<?php

declare(strict_types=1);

namespace AegisThread\Domain\Access;

/**
 * A persisted denial record (R14): actor reference, object reference,
 * action, decision, timestamp.
 *
 * tenantId and actorUserId are nullable ON PURPOSE: a denial must be
 * recordable even when the actor could not be resolved at all (missing or
 * unknown identity), in which case both references are NULL and the
 * record still names the target reference and the decision.
 *
 * Identity (id) is assigned outside the domain — constructor requires it
 * (infrastructure factory generates UUIDv7). NOT readonly (Doctrine
 * hydration).
 */
final class AccessDenial
{
    public const OBJECT_TYPE_DOCUMENT = 'document';

    public function __construct(
        private string $id,
        private ?string $tenantId,
        private ?string $actorUserId,
        private string $objectType,
        private string $objectId,
        private string $action,
        private string $decision,
        private \DateTimeImmutable $occurredAt,
    ) {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function tenantId(): ?string
    {
        return $this->tenantId;
    }

    public function actorUserId(): ?string
    {
        return $this->actorUserId;
    }

    public function objectType(): string
    {
        return $this->objectType;
    }

    public function objectId(): string
    {
        return $this->objectId;
    }

    public function action(): string
    {
        return $this->action;
    }

    public function decision(): string
    {
        return $this->decision;
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
