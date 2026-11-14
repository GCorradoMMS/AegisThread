<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support\Fakes;

use AegisThread\Domain\Tenant\Tenant;
use AegisThread\Domain\Tenant\TenantId;
use AegisThread\Domain\Tenant\TenantRepository;

/**
 * In-memory TenantRepository double. allIds() returns identities SORTED
 * (the same deterministic order the Doctrine adapter produces), so
 * iteration order in use cases under test is stable.
 */
final class FakeTenantRepository implements TenantRepository
{
    /** @var array<string, Tenant> keyed by tenant id */
    public array $tenants = [];

    public function add(Tenant $tenant): void
    {
        $this->tenants[$tenant->id()] = $tenant;
    }

    public function findById(TenantId $id): ?Tenant
    {
        return $this->tenants[$id->value()] ?? null;
    }

    public function allIds(): array
    {
        $ids = \array_keys($this->tenants);
        \sort($ids);

        return \array_map(static fn (string $id): TenantId => new TenantId($id), $ids);
    }
}
