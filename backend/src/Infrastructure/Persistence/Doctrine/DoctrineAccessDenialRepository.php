<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Persistence\Doctrine;

use AegisThread\Domain\Access\AccessDenial;
use AegisThread\Domain\Access\AccessDenialRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Doctrine ORM adapter for the AccessDenialRepository port (R14).
 */
final class DoctrineAccessDenialRepository implements AccessDenialRepository
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function add(AccessDenial $denial): void
    {
        $this->entityManager->persist($denial);
        $this->entityManager->flush();
    }
}
