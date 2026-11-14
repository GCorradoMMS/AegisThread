<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional;

use AegisThread\Infrastructure\Env\EnvContract;
use AegisThread\Tests\Support\JsonBody;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /api/configuration over the kernel: always HTTP 200 (DB-down is
 * data), Cache-Control no-store, all five sections plus generatedAt, and
 * per-variable set/unset visibility without values. Runs against the real
 * adapters — with no database in the test environment, degraded sections
 * are the expected outcome.
 */
final class ConfigurationEndpointTest extends WebTestCase
{
    public function testReportAlwaysAnswers200WithAllSections(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/configuration');
        $response = $client->getResponse();

        self::assertSame(200, $response->getStatusCode());
        // See HealthEndpointTest: Symfony's header bag computes 'no-store, private'.
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));

        $body = JsonBody::decode($response->getContent());

        self::assertSame(
            ['environment', 'runtime', 'database', 'migrations', 'extensions', 'ingestion', 'generatedAt'],
            \array_keys($body),
        );
        $environment = JsonBody::section($body, 'environment');
        self::assertArrayHasKey('name', $environment);
        self::assertSame('test', $environment['name']);
        self::assertSame(['php', 'framework'], \array_keys(JsonBody::section($body, 'runtime')));
        self::assertSame(['reachable', 'serverVersion'], \array_keys(JsonBody::section($body, 'database')));
        self::assertSame(['state', 'executed', 'latest'], \array_keys(JsonBody::section($body, 'migrations')));
        self::assertSame(['pgvector'], \array_keys(JsonBody::section($body, 'extensions')));
        $ingestion = JsonBody::section($body, 'ingestion');
        self::assertSame(
            ['maxDocumentBytes', 'embeddingDimension', 'retry', 'transport'],
            \array_keys($ingestion),
        );
        self::assertSame(['count', 'delayMs', 'multiplier'], \array_keys(JsonBody::section($ingestion, 'retry')));
        self::assertSame(['type', 'failureTransport'], \array_keys(JsonBody::section($ingestion, 'transport')));
    }

    public function testIngestionSectionCarriesTheEnvironmentResolvedValues(): void
    {
        // NOTE: this asserts the DOCUMENTED DEFAULTS — the canonical run
        // environment (CI, the reference stack) sets no INGESTION_*
        // overrides. A local backend/.env that overrides them would make
        // this test report the divergence — which is exactly the point of
        // NF4: the report must state the configured truth.
        $client = self::createClient();

        $client->request('GET', '/api/configuration');
        $ingestion = JsonBody::section(JsonBody::decode($client->getResponse()->getContent()), 'ingestion');

        // The multiplier travels as a JSON number: the float 2.0 decodes to
        // a plain numeric value (2 == 2.0), hence the float cast. The RAW
        // wire representation is pinned separately (testMultiplierWireFormat...).
        $retry = JsonBody::section($ingestion, 'retry');
        $transport = JsonBody::section($ingestion, 'transport');
        self::assertSame(52428800, $ingestion['maxDocumentBytes']);
        self::assertSame(1536, $ingestion['embeddingDimension']);
        self::assertSame(3, $retry['count']);
        self::assertSame(60000, $retry['delayMs']);
        self::assertIsNumeric($retry['multiplier']);
        self::assertSame(2.0, (float) $retry['multiplier']);
        self::assertSame('doctrine', $transport['type']);
        self::assertTrue($transport['failureTransport']);
    }

    /**
     * Pins the RAW wire format of the multiplier at string level (NOT a
     * decoded compare: JSON has no int/float distinction — 2 == 2.0
     * decodes equal). The representation is PHP-version dependent:
     * json_encode of the float 2.0 emits the literal `"multiplier":2` on
     * the runtime of record (PHP 8.5, ADR-0009 — verified 2026-11-08) and
     * emitted `"multiplier":2.0` before PHP 8.5. Either way it must be the
     * integral number two, never a quoted string or another value — which
     * is exactly why CI's configuration smoke parses JSON numerically
     * instead of grepping for one literal form.
     */
    public function testMultiplierRawWireFormatIsThePhpFloatRepresentation(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/configuration');
        $raw = (string) $client->getResponse()->getContent();

        self::assertMatchesRegularExpression(
            '/"multiplier":2(?:\.0)?[,}]/',
            $raw,
            'The raw response body must carry the multiplier as the bare JSON number 2 (PHP 8.5+) or 2.0 (PHP <= 8.4).',
        );
    }

    public function testRequiredVariablesAreVisibleAsSetFlagsOnly(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/configuration');
        $body = JsonBody::decode($client->getResponse()->getContent());

        $requiredVariables = JsonBody::section(JsonBody::section($body, 'environment'), 'requiredVariables');

        foreach (EnvContract::REQUIRED as $name => $purpose) {
            self::assertArrayHasKey($name, $requiredVariables);
            self::assertIsArray($requiredVariables[$name]);
            self::assertSame(['set'], \array_keys($requiredVariables[$name]));
            self::assertArrayHasKey('set', $requiredVariables[$name]);
            self::assertIsBool($requiredVariables[$name]['set']);
        }
    }

    public function testDatabaseDownIsDataNotAnOutage(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/configuration');
        $body = JsonBody::decode($client->getResponse()->getContent());

        // No database in the unit/test environment: the degraded values are
        // the CONTRACT — degraded data, never an error page.
        $database = JsonBody::section($body, 'database');
        self::assertArrayHasKey('reachable', $database);
        self::assertFalse($database['reachable']);
        self::assertArrayHasKey('serverVersion', $database);
        self::assertNull($database['serverVersion']);

        $migrations = JsonBody::section($body, 'migrations');
        self::assertArrayHasKey('state', $migrations);
        self::assertSame('unknown', $migrations['state']);

        $pgvector = JsonBody::section(JsonBody::section($body, 'extensions'), 'pgvector');
        self::assertArrayHasKey('available', $pgvector);
        self::assertFalse($pgvector['available']);
        self::assertArrayHasKey('version', $pgvector);
        self::assertNull($pgvector['version']);
    }
}
