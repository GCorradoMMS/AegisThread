<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * Resolves the acting user for the current request (provisional identity
 * mechanism — documented header, NO security baseline claims, OQ-16
 * remains open).
 *
 * Implemented in Infrastructure\Access; Interface\Http resolves actors
 * through this port and passes them into use cases.
 */
interface CurrentActor
{
    /**
     * @return Actor|null null when the actor cannot be resolved from the
     *                    current request context (missing/unknown
     *                    identity) — consumers deny
     */
    public function actor(): ?Actor;
}
