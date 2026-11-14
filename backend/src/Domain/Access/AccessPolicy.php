<?php

declare(strict_types=1);

namespace AegisThread\Domain\Access;

use AegisThread\Domain\Ingestion\Document;

/**
 * The pure object-level access policy (R13): user-only default.
 *
 * A document is accessible when the actor's tenant AND user identity match
 * the document's tenant and owner. Everything else denies. The decision
 * depends on nothing but the inputs — no ports, no framework, no storage.
 *
 * Cross-tenant objects are not expected to RESOLVE at all (scoped lookup
 * returns nothing); this policy is the second gate for the object that did
 * resolve within the tenant but belongs to another user.
 */
final class AccessPolicy
{
    public const DECISION_ALLOW = 'allow';
    public const DECISION_DENY = 'deny';

    public static function decide(string $actorUserId, string $actorTenantId, Document $document): string
    {
        return $document->ownerUserId() === $actorUserId
            && $document->tenantId() === $actorTenantId
            ? self::DECISION_ALLOW
            : self::DECISION_DENY;
    }

    public static function allows(string $actorUserId, string $actorTenantId, Document $document): bool
    {
        return self::DECISION_ALLOW === self::decide($actorUserId, $actorTenantId, $document);
    }
}
