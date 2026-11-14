<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Ingestion;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\SubmitDocument;
use AegisThread\Domain\Ingestion\DocumentContentRepository;
use AegisThread\Domain\Tenant\TenantId;
use AegisThread\Tests\Support\IngestionDatabaseTestCase;
use AegisThread\Tests\Support\InProcessConsole;
use AegisThread\Tests\Support\JsonBody;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * BYTEA round-trip regression (N3 / security Q2, 2026-11-08 review):
 * the authoritative source bytes (R4) must survive PostgreSQL BYTEA
 * storage EXACTLY, byte for byte.
 *
 * The write path stores content via base64 transport with a server-side
 * decode('base64') (DoctrineDocumentRepository::add) — binding the bytes
 * directly would truncate at the first NUL byte under pdo_pgsql's C-string
 * parameter transmission. The read path (DoctrineDocumentContentRepository::load)
 * reads BYTEA through the stream branch on the reference stack — verified
 * 2026-11-08 on pdo_pgsql / PHP 8.5.12 / PostgreSQL 18.6, where a bytea
 * fetch arrives as a stream resource; the repository's non-resource
 * fallback branch exists for drivers that stringify bytea (returning the
 * "\x…" text form would SILENTLY CORRUPT the pipeline input). The
 * assertions below pin EXACT byte equality, so either read path — and any
 * future driver-behavior drift — is caught: a text-form regression fails
 * here.
 *
 * The adversarial string carries 0x00, 0x5C (backslash), 0xFF, and
 * multi-byte UTF-8. It cannot traverse the PARSE stage by design — the
 * M2 text pipeline defines NUL bytes and invalid UTF-8 as malformed
 * (PlainTextDocumentParser, unit-tested separately) — so the second test
 * drives the parse-relevant byte subset (backslash + multi-byte UTF-8)
 * through the REAL worker pipeline and pins its byte equality through
 * parse and artifacts.
 */
#[Group('requires-db')]
final class ContentByteRoundTripTest extends IngestionDatabaseTestCase
{
    private const TENANT = 'b2000000-0000-4000-8000-000000000001';

    private const USER = 'b2000000-0000-4000-8000-0000000000b1';

    public function testAdversarialByteContentRoundTripsExactlyThroughTheContentRepository(): void
    {
        $this->seedActor(self::TENANT, self::USER, 'bytes');

        // NUL, backslash (bytea escape-format trigger), 0xFF (invalid
        // UTF-8 lead byte), and 2/3/4-byte UTF-8 sequences.
        $adversarial = 'nul:'."\x00".' backslash:'."\x5c".' high:'."\xff"
            .' multibyte: héllo wörld — 日本語 🛡';

        $submit = self::getContainer()->get(SubmitDocument::class);
        $result = ($submit)(
            new Actor(self::USER, self::TENANT),
            'byte-roundtrip.bin',
            'text/plain',
            $adversarial,
        );

        $contents = self::getContainer()->get(DocumentContentRepository::class);
        $loaded = $contents->load(new TenantId(self::TENANT), $result->documentId);

        self::assertNotNull($loaded, 'The submitted content must resolve for its tenant.');
        // EXACT byte equality (R4): byte-wise string comparison catches a
        // NUL truncation, an escape-format corruption, or a "\x…" text-form
        // read equally.
        self::assertSame($adversarial, $loaded, 'The stored bytes must round-trip exactly (R4).');

        // The recorded size is the TRUE byte length (the API surface
        // reports sizeBytes from this column).
        self::assertSame(
            \strlen($adversarial),
            $this->scalarInt('SELECT size_bytes FROM documents WHERE id = ?', [$result->documentId]),
            'size_bytes must equal the submitted byte length.',
        );
    }

    public function testBackslashAndMultibyteContentSurvivesTheRealPipelineParseExactly(): void
    {
        $this->seedActor(self::TENANT, self::USER, 'pipeline');

        $subset = 'backslash:'."\x5c".' multibyte: héllo wörld — 日本語 🛡';

        $client = self::getContainer()->get('test.client');
        \assert($client instanceof KernelBrowser);

        $client->request('POST', '/api/documents', [], [], [
            'CONTENT_TYPE' => 'text/plain',
            'HTTP_X_AEGIS_USER' => self::USER,
        ], $subset);

        $response = $client->getResponse();
        self::assertSame(202, $response->getStatusCode(), (string) $response->getContent());

        $submitted = JsonBody::decode($response->getContent());
        \assert(\is_string($submitted['documentId'] ?? null));
        $documentId = $submitted['documentId'];

        $consume = InProcessConsole::run('messenger:consume', [
            'receivers' => ['async_ingestion'],
            '--limit' => '1',
            '--time-limit' => '30',
            '--sleep' => '1',
        ], ['INGESTION_RETRY_DELAY_MS' => '10', 'INGESTION_RETRY_MULTIPLIER' => '1']);
        self::assertSame(0, $consume->exitCode, "messenger:consume failed:\n{$consume->output}");

        $client->request('GET', '/api/documents/'.$documentId.'/artifacts', [], [], [
            'HTTP_X_AEGIS_USER' => self::USER,
        ]);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $artifacts = JsonBody::decode($client->getResponse()->getContent());

        // The parse stage returned the source EXACTLY (text/plain passes
        // through unchanged) — no normalization, no backslash mangling,
        // no UTF-8 re-encoding.
        self::assertSame($subset, $artifacts['extractedText'] ?? null, 'extractedText must be byte-identical to the source (R4).');

        $chunks = JsonBody::section($artifacts, 'chunks');
        self::assertNotEmpty($chunks);
        self::assertSame(
            $subset,
            \implode('', \array_map(static fn ($c) => \is_array($c) && \is_string($c['text'] ?? null) ? $c['text'] : '', $chunks)),
            'The chunk texts must reassemble byte-identically (R4/R17).',
        );
    }
}
