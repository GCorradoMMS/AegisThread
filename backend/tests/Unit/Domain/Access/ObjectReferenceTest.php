<?php

declare(strict_types=1);

namespace AegisThread\Tests\Unit\Domain\Access;

use AegisThread\Domain\Access\ObjectReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The malformed-input denial path (R14 completeness): a reference that is
 * not a well-formed UUID cannot name any object — callers must deny it
 * WITHOUT a storage lookup (a raw uuid cast would 500 with no denial
 * record).
 */
final class ObjectReferenceTest extends TestCase
{
    #[DataProvider('wellFormedUuidProvider')]
    public function testWellFormedUuidsAreAccepted(string $value): void
    {
        self::assertTrue(ObjectReference::isWellFormedUuid($value));
    }

    /**
     * @return iterable<string, list<string>>
     */
    public static function wellFormedUuidProvider(): iterable
    {
        yield 'uuid v4 shape' => ['c1000000-0000-4000-8000-0000000000b1'];
        yield 'all zero (collection sentinel)' => ['00000000-0000-0000-0000-000000000000'];
        yield 'uppercase hex' => ['ABCDEF00-0000-4000-8000-0000000000B1'];
    }

    #[DataProvider('malformedReferenceProvider')]
    public function testMalformedReferencesAreRejected(string $value): void
    {
        self::assertFalse(ObjectReference::isWellFormedUuid($value));
    }

    /**
     * @return iterable<string, list<string>>
     */
    public static function malformedReferenceProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'path traversal shape' => ['../../etc/passwd'];
        yield 'prose' => ['not-a-uuid-at-all'];
        yield 'letter outside hex (the historical fixture bug)' => ['c1000000-0000-4000-8000-0000000000o1'];
        yield 'short group' => ['c1000000-0000-4000-800-0000000000b1'];
        yield 'missing dashes' => ['c100000000004000800000000000b1'];
        yield 'trailing garbage' => ['c1000000-0000-4000-8000-0000000000b1 '];
        // The S1 regression shape (2026-11-08 review): PCRE's $ anchor
        // matched BEFORE a final newline, so "<uuid>\n" (URL-encoded %0A
        // in a request path) passed the gate and reached the uuid-typed
        // storage lookup — a raw 500 with no denial record. The \z anchor
        // must keep every trailing-newline shape out.
        yield 'trailing LF' => ["c1000000-0000-4000-8000-0000000000b1\n"];
        yield 'trailing CRLF' => ["c1000000-0000-4000-8000-0000000000b1\r\n"];
        yield 'trailing bare CR' => ["c1000000-0000-4000-8000-0000000000b1\r"];
        yield 'sql metacharacters' => ["'; DROP TABLE users; --"];
    }
}
