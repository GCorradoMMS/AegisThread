<?php

declare(strict_types=1);

namespace AegisThread\Domain\Tenant;

/**
 * Tenant identity value object.
 *
 * Ports take this type as a REQUIRED parameter — that is the mechanism by
 * which no storage API admits an unscoped query (ADR-0010, R12).
 */
final readonly class TenantId
{
    public function __construct(
        private string $value,
    ) {
    }

    public function value(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
