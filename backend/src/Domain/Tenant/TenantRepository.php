<?php

declare(strict_types=1);

namespace AegisThread\Domain\Tenant;

/**
 * Persistence port for Tenant aggregates (ADR-0010).
 *
 * allIds() enumerates the scoping units themselves; every OTHER storage
 * port in the system takes a TenantId as a required parameter, so this is
 * the only tenant-crossing read and it returns identities only.
 */
interface TenantRepository
{
    public function add(Tenant $tenant): void;

    public function findById(TenantId $id): ?Tenant;

    /** @return list<TenantId> */
    public function allIds(): array;
}
