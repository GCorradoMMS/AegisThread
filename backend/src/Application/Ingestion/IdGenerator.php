<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * Generates storage identities outside the domain (the domain stays
 * framework-free; the infrastructure adapter generates UUIDv7).
 */
interface IdGenerator
{
    public function generate(): string;
}
