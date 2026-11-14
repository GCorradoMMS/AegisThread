<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Access;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\CurrentActor;
use AegisThread\Domain\Access\ObjectReference;
use AegisThread\Domain\User\UserRepository;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Provisional request identity through the documented X-Aegis-User header
 * (provisional identity mechanism — NO security-baseline claims, OQ-16
 * remains open; the header is unauthenticated by design until the auth
 * decision lands).
 *
 * Resolution: the header value is a user identifier; the actor's tenant
 * comes from that user's row (ADR-0010: every user belongs to exactly one
 * tenant). Unresolvable identity — missing header, empty value, unknown
 * user — yields null, which consumers treat as a denial with a persisted
 * record (R13, R14).
 */
final class HeaderCurrentActor implements CurrentActor
{
    public const HEADER = 'X-Aegis-User';

    public function __construct(
        private readonly RequestStack $requests,
        private readonly UserRepository $users,
    ) {
    }

    public function actor(): ?Actor
    {
        $request = $this->requests->getCurrentRequest();

        if (null === $request) {
            return null;
        }

        $userId = \trim((string) $request->headers->get(self::HEADER, ''));

        // A malformed identifier is unresolvable identity (same answer as
        // an unknown user): the consumer's guard records the denial. The
        // storage lookup must never see a non-UUID value — PostgreSQL
        // would reject the cast with a raw error (a 500, no record).
        if ('' === $userId || !ObjectReference::isWellFormedUuid($userId)) {
            return null;
        }

        $user = $this->users->findById($userId);

        if (null === $user) {
            return null;
        }

        return new Actor($user->id(), $user->tenantId());
    }
}
