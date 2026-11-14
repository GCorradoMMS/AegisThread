<?php

declare(strict_types=1);

namespace AegisThread\Domain\Tenant;

/**
 * A tenant organization (ADR-0010).
 *
 * Deliberately NOT readonly: Doctrine hydrates this aggregate through
 * reflection, which cannot initialize readonly promoted properties.
 *
 * Identity is assigned outside the domain — the constructor keeps it
 * required so an id-less Tenant cannot exist (see the TenantFactory in the
 * Infrastructure\Persistence\Doctrine namespace for UUIDv7 generation).
 */
final class Tenant
{
    public function __construct(
        private string $id,
        private string $name,
        private \DateTimeImmutable $createdAt = new \DateTimeImmutable(),
    ) {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
