<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion\Message;

/**
 * The queue payload for one ingestion task (R10: identifiers/references
 * only, never content).
 *
 * Construction is the minimality guard: the DTO has exactly three string
 * identifier fields and no other members, so no document content can be
 * serialized into the payload. Marker-scan tests over the live queue rows
 * (ingestion and failed queues) verify the same property after transport
 * serialization.
 */
final readonly class ProcessDocumentMessage
{
    public function __construct(
        public readonly string $documentId,
        public readonly string $tenantId,
        public readonly string $ownerUserId,
    ) {
    }
}
