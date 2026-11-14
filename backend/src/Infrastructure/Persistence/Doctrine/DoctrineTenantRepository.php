<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Persistence\Doctrine;

use AegisThread\Domain\Tenant\Tenant;
use AegisThread\Domain\Tenant\TenantId;
use AegisThread\Domain\Tenant\TenantRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Doctrine ORM adapter for the TenantRepository port.
 *
 * allIds() is the ONLY tenant-crossing read in the system (the port
 * docblock's contract): it enumerates the scoping units themselves and
 * returns identities only.
 */
final class DoctrineTenantRepository implements TenantRepository
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function add(Tenant $tenant): void
    {
        $this->entityManager->persist($tenant);
        $this->entityManager->flush();
    }

    public function findById(TenantId $id): ?Tenant
    {
        /** @var Tenant|null $tenant */
        $tenant = $this->entityManager->find(Tenant::class, $id->value());

        return $tenant;
    }

    public function allIds(): array
    {
        $ids = $this->entityManager
            ->createQueryBuilder()
            ->select('t.id')
            ->from(Tenant::class, 't')
            ->orderBy('t.id')
            ->getQuery()
            ->getSingleColumnResult();

        return \array_values(\array_map(
            static fn (mixed $id): TenantId => new TenantId(self::str($id)),
            $ids,
        ));
    }

    private static function str(mixed $value): string
    {
        \assert(\is_string($value));

        return $value;
    }
}
