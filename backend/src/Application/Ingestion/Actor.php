<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * The resolved identity of the acting user (provisional identity, see
 * HeaderCurrentActor in Infrastructure — NO security claims).
 *
 * Plain data: use cases receive this explicitly, the HTTP layer resolves
 * it through the CurrentActor port.
 */
final readonly class Actor
{
    public function __construct(
        public readonly string $userId,
        public readonly string $tenantId,
    ) {
    }
}
