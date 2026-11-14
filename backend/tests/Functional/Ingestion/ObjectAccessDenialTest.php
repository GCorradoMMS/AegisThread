<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Ingestion;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\DocumentAccessGuard;
use AegisThread\Application\Ingestion\SubmitDocument;
use AegisThread\Tests\Support\IngestionDatabaseTestCase;
use AegisThread\Tests\Support\JsonBody;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * R13/R14 object-level access: user-only visibility is enforced and every
 * denied attempt is recorded BEFORE the answer — 100 % of denials carry
 * actor reference, object reference, action, decision, timestamp. The
 * denial response body is static: no target content ever appears (R14).
 *
 * Identity is provisional (documented header) — no security-baseline
 * claims; the access DECISION mechanics are what this suite proves.
 */
#[Group('requires-db')]
final class ObjectAccessDenialTest extends IngestionDatabaseTestCase
{
    private const TENANT_A = 'c1000000-0000-4000-8000-000000000001';

    private const USER_OWNER = 'c1000000-0000-4000-8000-0000000000b1';

    private const USER_SAME_TENANT = 'c1000000-0000-4000-8000-0000000000b2';

    private const TENANT_B = 'c1000000-0000-4000-8000-000000000009';

    private const USER_CROSS_TENANT = 'c1000000-0000-4000-8000-0000000000b3';

    private const SECRET_FILENAME = 'owner-private-filename.txt';

    private const SECRET_CONTENT = 'owner private content DO NOT LEAK 8817';

    private function client(): KernelBrowser
    {
        $client = self::getContainer()->get('test.client');
        \assert($client instanceof KernelBrowser);

        return $client;
    }

    public function testEveryDeniedAttemptIsDeniedAndRecordedWithNoTargetContent(): void
    {
        $this->seedActor(self::TENANT_A, self::USER_OWNER, 'owner');
        $this->seedActor(self::TENANT_A, self::USER_SAME_TENANT, 'peer');
        $this->seedActor(self::TENANT_B, self::USER_CROSS_TENANT, 'outsider');

        $submit = self::getContainer()->get(SubmitDocument::class);
        $result = ($submit)(new Actor(self::USER_OWNER, self::TENANT_A), self::SECRET_FILENAME, 'text/plain', self::SECRET_CONTENT);
        $documentId = $result->documentId;

        $client = $this->client();

        // (attempt, header user, method+path, expected denial object
        // reference): targeted attempts name the target; the anonymous
        // list/submit attempts carry the collection sentinel on purpose
        // (DocumentAccessGuard::requireActor).
        $attempts = [
            ['same-tenant read', self::USER_SAME_TENANT, 'GET', '/api/documents/'.$documentId, $documentId],
            ['cross-tenant read', self::USER_CROSS_TENANT, 'GET', '/api/documents/'.$documentId, $documentId],
            ['same-tenant artifacts', self::USER_SAME_TENANT, 'GET', '/api/documents/'.$documentId.'/artifacts', $documentId],
            ['cross-tenant artifacts', self::USER_CROSS_TENANT, 'GET', '/api/documents/'.$documentId.'/artifacts', $documentId],
            ['same-tenant delete', self::USER_SAME_TENANT, 'DELETE', '/api/documents/'.$documentId, $documentId],
            ['cross-tenant delete', self::USER_CROSS_TENANT, 'DELETE', '/api/documents/'.$documentId, $documentId],
            ['anonymous read', null, 'GET', '/api/documents/'.$documentId, $documentId],
            ['anonymous list', null, 'GET', '/api/documents', DocumentAccessGuard::COLLECTION_OBJECT_ID],
            ['anonymous submit', null, 'POST', '/api/documents', DocumentAccessGuard::COLLECTION_OBJECT_ID],
        ];

        $denialsBefore = $this->denialCount();

        foreach ($attempts as $index => [$label, $asUser, $method, $path, $expectedObjectId]) {
            $server = ['CONTENT_TYPE' => 'text/plain'];
            if (null !== $asUser) {
                $server['HTTP_X_AEGIS_USER'] = $asUser;
            }

            $client->request($method, $path, [], [], $server, 'body-carrying-request');

            $response = $client->getResponse();
            self::assertSame(404, $response->getStatusCode(), \sprintf('Attempt #%d (%s) must be a 404.', $index, $label));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

            $body = JsonBody::decode($response->getContent());
            self::assertSame(
                ['error' => ['code' => 'not_found', 'message' => 'the requested document is not available']],
                $body,
                \sprintf('Attempt #%d (%s): the denial body is static.', $index, $label),
            );
            self::assertStringNotContainsString(self::SECRET_FILENAME, (string) $response->getContent(), 'The response must not carry the target filename.');
            self::assertStringNotContainsString(self::SECRET_CONTENT, (string) $response->getContent(), 'The response must not carry target content.');

            // Exactly one NEW denial row was persisted BEFORE the answer.
            $denialsAfter = $this->denialCount();
            self::assertSame(
                $denialsBefore + 1,
                $denialsAfter,
                \sprintf('Attempt #%d (%s) must be recorded (100 %% of denials, R14).', $index, $label),
            );
            $denialsBefore = $denialsAfter;

            $denial = $this->latestDenial();
            self::assertSame('deny', $denial['decision']);
            self::assertSame('document', $denial['object_type']);
            self::assertSame($expectedObjectId, $denial['object_id'], \sprintf(
                'Attempt #%d (%s): the denial names the expected reference '
                .'(target reference for targeted attempts, collection sentinel for collection attempts).',
                $index,
                $label,
            ));
            self::assertNotNull($denial['occurred_at']);
        }

        // The recorded actors match the attempts (including the anonymous
        // NULL-actor records, R14's real states).
        $recorded = $this->connection->fetchAllAssociative(
            'SELECT tenant_id, actor_user_id, action FROM access_denials ORDER BY occurred_at, id',
        );
        self::assertCount(\count($attempts), $recorded);
        self::assertNull($recorded[7]['tenant_id'], 'The anonymous list denial records a NULL tenant.');
        self::assertNull($recorded[7]['actor_user_id']);
        self::assertSame('document.list', $recorded[7]['action']);
        self::assertNull($recorded[8]['actor_user_id'], 'The anonymous submit denial records a NULL actor.');
        self::assertSame('document.submit', $recorded[8]['action']);
        self::assertSame(self::TENANT_A, $recorded[0]['tenant_id']);
        self::assertSame(self::USER_SAME_TENANT, $recorded[0]['actor_user_id']);
        self::assertSame('document.read', $recorded[0]['action']);
        self::assertSame(self::TENANT_B, $recorded[1]['tenant_id']);
        self::assertSame(self::USER_CROSS_TENANT, $recorded[1]['actor_user_id']);

        // Deletion attempts did NOT delete (the document survives).
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM documents WHERE id = ?', [$documentId]));

        // Control: the owner's own access is allowed.
        $client->request('GET', '/api/documents/'.$documentId, [], [], [
            'HTTP_X_AEGIS_USER' => self::USER_OWNER,
        ]);
        self::assertSame(200, $client->getResponse()->getStatusCode());
    }

    /**
     * Malformed identifiers (non-UUID document id, non-UUID identity
     * header) must land on the SAME denial path as well-formed ones —
     * recorded denial first, then the static 404. A raw PostgreSQL uuid
     * cast error (500, no record) would break the 100 %-of-denials-
     * recorded contract (R14) for the malformed-input class.
     */
    public function testMalformedIdentifiersAreDeniedAndRecordedLikeWellFormedOnes(): void
    {
        $this->seedActor(self::TENANT_A, self::USER_OWNER, 'owner');
        $submit = self::getContainer()->get(SubmitDocument::class);
        $result = ($submit)(new Actor(self::USER_OWNER, self::TENANT_A), self::SECRET_FILENAME, 'text/plain', self::SECRET_CONTENT);
        $documentId = $result->documentId;

        $client = $this->client();

        // (attempt, header user, path, expected denial object reference)
        $attempts = [
            // A non-UUID target reference names no object: the record
            // carries the collection sentinel (the malformed reference
            // cannot be stored in the UUID-typed column at all).
            ['malformed document id', self::USER_OWNER, '/api/documents/not-a-uuid-at-all', DocumentAccessGuard::COLLECTION_OBJECT_ID],
            // A non-UUID identity header is unresolvable identity: the
            // targeted denial records the (well-formed) target reference.
            ['malformed identity header', 'garbage-user-header', '/api/documents/'.$documentId, $documentId],
        ];

        $denialsBefore = $this->denialCount();

        foreach ($attempts as $index => [$label, $asUser, $path, $expectedObjectId]) {
            $client->request('GET', $path, [], [], ['HTTP_X_AEGIS_USER' => $asUser]);

            $response = $client->getResponse();
            self::assertSame(404, $response->getStatusCode(), \sprintf('Attempt #%d (%s) must be a 404, never a 500.', $index, $label));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

            $body = JsonBody::decode($response->getContent());
            self::assertSame(
                ['error' => ['code' => 'not_found', 'message' => 'the requested document is not available']],
                $body,
                \sprintf('Attempt #%d (%s): the denial body is static.', $index, $label),
            );
            self::assertStringNotContainsString(self::SECRET_FILENAME, (string) $response->getContent(), 'The response must not carry the target filename.');
            self::assertStringNotContainsString(self::SECRET_CONTENT, (string) $response->getContent(), 'The response must not carry target content.');

            // Exactly one NEW denial row was persisted BEFORE the answer.
            $denialsAfter = $this->denialCount();
            self::assertSame($denialsBefore + 1, $denialsAfter, \sprintf('Attempt #%d (%s) must be recorded (R14).', $index, $label));
            $denialsBefore = $denialsAfter;

            $denial = $this->latestDenial();
            self::assertSame('deny', $denial['decision']);
            self::assertSame($expectedObjectId, $denial['object_id'], \sprintf('Attempt #%d (%s): the expected denial reference.', $index, $label));
        }

        // The malformed-header attempt recorded NULL actor references
        // (unresolvable identity, R14's real states).
        $denial = $this->latestDenial();
        self::assertNull($denial['tenant_id']);
        self::assertNull($denial['actor_user_id']);
        self::assertSame('document.read', $denial['action']);

        // The malformed-id attempt was NOT a destructive side effect: the
        // well-formed document still resolves for its owner.
        $client->request('GET', '/api/documents/'.$documentId, [], [], [
            'HTTP_X_AEGIS_USER' => self::USER_OWNER,
        ]);
        self::assertSame(200, $client->getResponse()->getStatusCode());
    }

    /**
     * S1 regression (2026-11-08 review): a documentId with a TRAILING
     * NEWLINE — the URL-encoded wire form %0A — must land on the
     * malformed-identifier denial path. The old `$`-anchored UUID gate
     * matched before a final newline, so "<uuid>\n" passed the gate,
     * reached the uuid-typed storage lookup, and answered 500 with the
     * raw PostgreSQL cast error (echoing attacker input) and NO denial
     * record. Routing decodes the path BEFORE matching, so the controller
     * genuinely receives "<uuid>\n" — pinned here over the real routes
     * (show, artifacts, delete) with the exact contract: static 404, one
     * recorded denial, no target content, no destructive effect.
     */
    public function testTrailingNewlineDocumentIdsAreDeniedAndRecordedOnEveryTargetedRoute(): void
    {
        $this->seedActor(self::TENANT_A, self::USER_OWNER, 'owner');
        $submit = self::getContainer()->get(SubmitDocument::class);
        $result = ($submit)(new Actor(self::USER_OWNER, self::TENANT_A), self::SECRET_FILENAME, 'text/plain', self::SECRET_CONTENT);
        $documentId = $result->documentId;

        $client = $this->client();

        $attempts = [
            ['trailing-newline read', 'GET', '/api/documents/'.$documentId.'%0A'],
            ['trailing-newline artifacts', 'GET', '/api/documents/'.$documentId.'%0A/artifacts'],
            ['trailing-newline delete', 'DELETE', '/api/documents/'.$documentId.'%0A'],
        ];

        $denialsBefore = $this->denialCount();

        foreach ($attempts as $index => [$label, $method, $path]) {
            $client->request($method, $path, [], [], ['HTTP_X_AEGIS_USER' => self::USER_OWNER]);

            $response = $client->getResponse();
            self::assertSame(404, $response->getStatusCode(), \sprintf('Attempt #%d (%s) must be a 404, never a 500.', $index, $label));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

            $body = JsonBody::decode($response->getContent());
            self::assertSame(
                ['error' => ['code' => 'not_found', 'message' => 'the requested document is not available']],
                $body,
                \sprintf('Attempt #%d (%s): the denial body is static.', $index, $label),
            );
            self::assertStringNotContainsString(self::SECRET_FILENAME, (string) $response->getContent(), 'The response must not carry the target filename.');
            self::assertStringNotContainsString(self::SECRET_CONTENT, (string) $response->getContent(), 'The response must not carry target content.');

            // Exactly one NEW denial row was persisted BEFORE the answer
            // (100 % of denials recorded — the old bug skipped the record).
            $denialsAfter = $this->denialCount();
            self::assertSame($denialsBefore + 1, $denialsAfter, \sprintf('Attempt #%d (%s) must be recorded (R14).', $index, $label));
            $denialsBefore = $denialsAfter;

            $denial = $this->latestDenial();
            self::assertSame('deny', $denial['decision']);
            // "<uuid>\n" is NOT a well-formed reference: it cannot be
            // stored in the UUID-typed record column, so the record
            // carries the collection sentinel — like every malformed
            // identifier (DocumentAccessGuard::recordableReference).
            self::assertSame(
                DocumentAccessGuard::COLLECTION_OBJECT_ID,
                $denial['object_id'],
                \sprintf('Attempt #%d (%s): the malformed-with-newline reference must record the sentinel, not the raw input.', $index, $label),
            );
        }

        // The attempts had no destructive side effect: the document
        // survives and still resolves for its owner.
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM documents WHERE id = ?', [$documentId]));
        $client->request('GET', '/api/documents/'.$documentId, [], [], [
            'HTTP_X_AEGIS_USER' => self::USER_OWNER,
        ]);
        self::assertSame(200, $client->getResponse()->getStatusCode());
    }

    private function denialCount(): int
    {
        return $this->scalarInt('SELECT COUNT(*) FROM access_denials');
    }

    /**
     * @return array<string, mixed>
     */
    private function latestDenial(): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM access_denials ORDER BY occurred_at DESC, id DESC LIMIT 1',
        );
        \assert(\is_array($row));

        return $row;
    }
}
