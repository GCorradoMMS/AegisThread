<?php

declare(strict_types=1);

namespace AegisThread\Domain\Access;

/**
 * Persistence port for denial records (R14).
 */
interface AccessDenialRepository
{
    public function add(AccessDenial $denial): void;
}
