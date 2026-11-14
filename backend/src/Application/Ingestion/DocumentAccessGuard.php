<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

use AegisThread\Domain\Access\AccessDenial;
use AegisThread\Domain\Access\AccessPolicy;
use AegisThread\Domain\Access\ObjectReference;
use AegisThread\Domain\Ingestion\Document;
use AegisThread\Domain\Ingestion\DocumentRepository;
use AegisThread\Domain\Tenant\TenantId;

/**
 * Shared access flow for single-document use cases (R12, R13, R14).
 *
 * Resolution is tenant-scoped: a document of ANOTHER TENANT cannot resolve
 * at all. Whatever remains unresolved — absent id, cross-tenant absence,
 * cross-user owner mismatch, or an actor that could not be resolved at all
 * — is denied the same way: the denial record is persisted FIRST (R14:
 * actor, object reference, decision, timestamp), then the static denial
 * exception flies; the HTTP layer answers 404 with a static body.
 */
final class DocumentAccessGuard
{
    /** Object reference recorded for denials on the collection route. */
    public const COLLECTION_OBJECT_ID = '00000000-0000-0000-0000-000000000000';

    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly DenialRecorder $denials,
    ) {
    }

    /**
     * @param string $action e.g. 'document.read'
     *
     * @throws DocumentAccessDeniedException the denial is already recorded
     */
    public function accessibleDocument(?Actor $actor, ?string $documentId, string $action): Document
    {
        $document = null;

        // A malformed reference is NOT looked up at all: PostgreSQL would
        // reject the uuid cast with a raw error — a 500 with no denial
        // record. It denies below, like any unresolvable target (R14).
        if (null !== $actor && null !== $documentId && ObjectReference::isWellFormedUuid($documentId)) {
            // Scoped lookup: cross-tenant objects do not resolve (R12).
            $document = $this->documents->findById(new TenantId($actor->tenantId), $documentId);
        }

        $allowed = null !== $actor
            && null !== $document
            && AccessPolicy::DECISION_ALLOW === AccessPolicy::decide($actor->userId, $actor->tenantId, $document);

        if (!$allowed) {
            $this->denials->record(
                $actor?->tenantId,
                $actor?->userId,
                AccessDenial::OBJECT_TYPE_DOCUMENT,
                self::recordableReference($documentId),
                $action,
            );

            throw new DocumentAccessDeniedException();
        }

        return $document;
    }

    /**
     * Identity-only denial path for routes without a target object (the
     * collection route): the denial is recorded with the collection object
     * reference, then the static denial exception flies.
     *
     * @throws DocumentAccessDeniedException the denial is already recorded
     */
    public function requireActor(?Actor $actor, string $action): Actor
    {
        if (null !== $actor) {
            return $actor;
        }

        $this->denials->record(
            null,
            null,
            AccessDenial::OBJECT_TYPE_DOCUMENT,
            self::COLLECTION_OBJECT_ID,
            $action,
        );

        throw new DocumentAccessDeniedException();
    }

    /**
     * The object reference a denial RECORD may carry. A well-formed
     * reference names the target; a malformed one does not name an object
     * (and cannot be stored in the UUID-typed record column at all), so
     * the collection sentinel is the truthful record there.
     */
    private static function recordableReference(?string $documentId): string
    {
        return null !== $documentId && ObjectReference::isWellFormedUuid($documentId)
            ? $documentId
            : self::COLLECTION_OBJECT_ID;
    }
}
