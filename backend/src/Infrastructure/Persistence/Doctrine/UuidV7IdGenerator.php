<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Persistence\Doctrine;

use AegisThread\Application\Ingestion\IdGenerator;
use Symfony\Component\Uid\Uuid;

/**
 * UUIDv7 identity generation (time-ordered, lexicographically sortable —
 * the queue purge and listing paths benefit from ordered ids).
 *
 * The Symfony import lives here, in Infrastructure, on purpose: the domain
 * stays framework-free (purity boundary).
 */
final class UuidV7IdGenerator implements IdGenerator
{
    public function generate(): string
    {
        return Uuid::v7()->toRfc4122();
    }
}
