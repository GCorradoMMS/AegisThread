<?php

declare(strict_types=1);

namespace AegisThread\Domain\Access;

/**
 * Format check for object/actor references carried by access decisions and
 * denial records (R14).
 *
 * A reference that is not a well-formed UUID cannot name ANY object: a
 * storage lookup with it would be rejected by PostgreSQL's uuid cast with
 * a raw error — an uncaught 500 with NO denial record, which would break
 * the 100 %-of-denials-recorded contract (R14) for the malformed-input
 * class. Callers validate at the edge instead: a malformed reference is
 * denied like any unresolvable target (persisted record first, then the
 * static denial answer).
 */
final class ObjectReference
{
    /**
     * Canonical 8-4-4-4-12 hexadecimal UUID shape, anchored EXACTLY:
     * \A/\z (not ^/$) — PCRE's $ also matches BEFORE a trailing newline,
     * so a reference like "<uuid>\n" (URL-encoded %0A in a request path)
     * would pass this gate, reach the uuid-typed storage lookup, and
     * 500 with a raw PostgreSQL cast error and no denial record (S1,
     * 2026-11-08 review). \z is the absolute end-of-string anchor.
     */
    private const UUID_PATTERN = '/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/';

    public static function isWellFormedUuid(string $value): bool
    {
        return 1 === \preg_match(self::UUID_PATTERN, $value);
    }
}
