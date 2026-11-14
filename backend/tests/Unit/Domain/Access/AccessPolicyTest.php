<?php

declare(strict_types=1);

namespace AegisThread\Tests\Unit\Domain\Access;

use AegisThread\Domain\Access\AccessPolicy;
use AegisThread\Domain\Ingestion\Document;
use PHPUnit\Framework\TestCase;

/**
 * The pure object-level access policy matrix (R13, user-only default).
 */
final class AccessPolicyTest extends TestCase
{
    public function testOwnerWithinSameTenantIsAllowed(): void
    {
        $document = $this->document(ownerUserId: 'user-1', tenantId: 'tenant-1');

        self::assertTrue(AccessPolicy::allows('user-1', 'tenant-1', $document));
        self::assertSame(AccessPolicy::DECISION_ALLOW, AccessPolicy::decide('user-1', 'tenant-1', $document));
    }

    public function testDifferentUserInSameTenantIsDenied(): void
    {
        $document = $this->document(ownerUserId: 'user-1', tenantId: 'tenant-1');

        self::assertFalse(AccessPolicy::allows('user-2', 'tenant-1', $document));
        self::assertSame(AccessPolicy::DECISION_DENY, AccessPolicy::decide('user-2', 'tenant-1', $document));
    }

    public function testSameUserInDifferentTenantIsDenied(): void
    {
        $document = $this->document(ownerUserId: 'user-1', tenantId: 'tenant-1');

        self::assertFalse(AccessPolicy::allows('user-1', 'tenant-2', $document));
    }

    public function testBothMismatchedIsDenied(): void
    {
        $document = $this->document(ownerUserId: 'user-1', tenantId: 'tenant-1');

        self::assertFalse(AccessPolicy::allows('user-9', 'tenant-9', $document));
    }

    private function document(string $ownerUserId, string $tenantId): Document
    {
        return new Document(
            id: 'doc-1',
            tenantId: $tenantId,
            ownerUserId: $ownerUserId,
            filename: 'a.txt',
            contentType: 'text/plain',
            sourceContent: 'content',
        );
    }
}
