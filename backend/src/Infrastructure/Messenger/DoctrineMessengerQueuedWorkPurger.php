<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Messenger;

use AegisThread\Application\Ingestion\Message\ProcessDocumentMessage;
use AegisThread\Application\Ingestion\QueuedWorkPurger;
use AegisThread\Domain\Tenant\TenantId;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Envelope;

/**
 * Doctrine-transport adapter for the QueuedWorkPurger port (R11
 * delete-wins): removes the queued AND failed task rows of one document,
 * so no replayable work outlives it.
 *
 * Runs on the same DBAL connection as the surrounding DeleteDocument
 * transaction — the purge commits or rolls back with the deletion.
 *
 * Mechanism: a LIKE prefilter on the serialized payload (UUID identifiers
 * contain no SQL LIKE wildcards), then an EXACT decode-match: only rows
 * whose payload decodes to a ProcessDocumentMessage carrying precisely
 * this document's identifiers are deleted. Any other row stays untouched.
 * The decode mirrors the transport's own storage shape — PhpSerializer
 * stores addslashes(serialize(Envelope)) — and allows ONLY the envelope
 * and identifier DTO classes (a hostile or foreign payload decodes to
 * null, never to arbitrary classes).
 *
 * Queue names mirror config/packages/messenger.yaml (queue_name separation
 * of the Doctrine transport); the marker-scan tests over both queues
 * verify this pairing behaviorally.
 */
final class DoctrineMessengerQueuedWorkPurger implements QueuedWorkPurger
{
    private const QUEUE_TABLE = 'messenger_messages';

    private const INGESTION_QUEUE = 'ingestion';

    private const FAILED_QUEUE = 'failed';

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function purgeForDocument(TenantId $tenantId, string $documentId): void
    {
        $candidates = $this->connection->fetchAllAssociative(
            \sprintf(
                'SELECT id, body FROM %s WHERE queue_name IN (?, ?) AND body LIKE ?',
                self::QUEUE_TABLE,
            ),
            [self::INGESTION_QUEUE, self::FAILED_QUEUE, '%'.$documentId.'%'],
        );

        foreach ($candidates as $candidate) {
            $body = $candidate['body'];
            \assert(\is_string($body));

            $message = self::decodePayload($body);

            if (null === $message
                || $message->documentId !== $documentId
                || $message->tenantId !== $tenantId->value()
            ) {
                continue;
            }

            $this->connection->executeStatement(
                \sprintf('DELETE FROM %s WHERE id = ?', self::QUEUE_TABLE),
                [$candidate['id']],
            );
        }
    }

    /**
     * Decodes a serialized queue payload in the transport's own storage
     * shape — PhpSerializer stores addslashes(serialize(Envelope)), so the
     * body is an ESCAPED envelope, not a bare message — allowing ONLY the
     * Envelope and identifier DTO classes. A hostile or foreign payload
     * decodes to null instead of instantiating arbitrary classes; a bare
     * (legacy/unwrapped) ProcessDocumentMessage body also decodes.
     */
    private static function decodePayload(string $body): ?ProcessDocumentMessage
    {
        $decoded = @\unserialize(\stripslashes($body), [
            'allowed_classes' => [Envelope::class, ProcessDocumentMessage::class],
        ]);

        $message = $decoded instanceof Envelope ? $decoded->getMessage() : $decoded;

        return $message instanceof ProcessDocumentMessage ? $message : null;
    }
}
