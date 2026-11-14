<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Persistence\Doctrine;

use AegisThread\Domain\Tenant\Tenant;
use Symfony\Component\Uid\Uuid;

/**
 * Assigns identity outside the domain and constructs Tenant aggregates.
 *
 * The Symfony import lives here, in Infrastructure, on purpose: the domain
 * stays framework-free (purity boundary).
 */
final class TenantFactory
{
    public function create(string $name, ?\DateTimeImmutable $createdAt = null): Tenant
    {
        return new Tenant(
            id: Uuid::v7()->toRfc4122(),
            name: $name,
            createdAt: $createdAt ?? new \DateTimeImmutable(),
        );
    }
}
