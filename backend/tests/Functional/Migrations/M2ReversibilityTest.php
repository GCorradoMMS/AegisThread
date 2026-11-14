<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Migrations;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\GetDocument;
use AegisThread\Application\Ingestion\GetDocumentArtifacts;
use AegisThread\Application\Ingestion\SubmitDocument;
use AegisThread\Kernel;
use AegisThread\Tests\Support\ConsoleResult;
use AegisThread\Tests\Support\DatabaseMigrations;
use AegisThread\Tests\Support\RawSchemaFixtures;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * AC-14 / R16: the M2 migration set reverses cleanly on a DATA-BEARING
 * database — tenants, a user, a document with source content, and chunks
 * with pgvector embeddings and the HNSW index in place — then re-applies
 * and the pipeline demonstrably works on the re-applied schema.
 *
 * Stepwise down through EVERY M2 version (five steps), each asserted for
 * the exact schema elements that version contributed; then up again and a
 * pipeline smoke (submit → consume → completed) proves the re-applied
 * schema serves the real application path, not just raw SQL.
 */
#[Group('requires-db')]
final class M2ReversibilityTest extends KernelTestCase
{
    private const TENANT_A = '11111111-1111-4111-8111-111111111111';
    private const USER_A = '22222222-2222-4222-8222-222222222222';
    private const DOCUMENT_A = '33333333-3333-4333-8333-333333333333';

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();

        $connection = self::getContainer()->get('doctrine')->getConnection();
        \assert($connection instanceof Connection);
        $this->connection = $connection;

        DatabaseMigrations::assertDatabaseExists($this->connection);
    }

    public function testStepwiseDownThroughEveryM2VersionOnDataBearingDatabase(): void
    {
        // Fresh, fully applied schema.
        $reset = DatabaseMigrations::migrate('first');
        self::assertSame(0, $reset->exitCode, $reset->output);
        $up = DatabaseMigrations::migrate();
        self::assertSame(0, $up->exitCode, $up->output);

        // Seed data at every M2 level: tenant, user, document with source
        // content, chunks with embeddings (vector literals), denial record.
        RawSchemaFixtures::seedTenant($this->connection, self::TENANT_A, 'reversibility');
        RawSchemaFixtures::seedUser($this->connection, self::USER_A, self::TENANT_A, 'reversibility@example.com');
        RawSchemaFixtures::seedDocumentWithChunks(
            $this->connection,
            self::DOCUMENT_A,
            self::TENANT_A,
            self::USER_A,
            'reversible source content',
            [
                ['position' => 0, 'text' => 'chunk zero', 'embedding' => $this->literal1536([0.1, 0.9, 0.5])],
                ['position' => 1, 'text' => 'chunk one', 'embedding' => $this->literal1536([0.8, 0.2, 0.4])],
            ],
        );
        $this->connection->executeStatement(
            'INSERT INTO access_denials (id, tenant_id, actor_user_id, object_type, object_id, action, decision, occurred_at)'
            ." VALUES ('44444444-4444-4444-8444-444444444444', ?, ?, 'document', ?, 'document.read', 'deny', now())",
            [self::TENANT_A, self::USER_A, self::DOCUMENT_A],
        );

        $this->assertHnswIndexPresent();

        // Step 1: down to 20261101000004 — the queue table goes, data below stays.
        $step = DatabaseMigrations::migrate('DoctrineMigrations\Version20261101000004');
        self::assertSame(0, $step->exitCode, $step->output);
        $this->assertTableGone('messenger_messages');
        $this->assertTablePresent('access_denials');
        $this->assertTablePresent('document_chunks');
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM document_chunks'));

        // Step 2: down to 20261101000003 — the denial records go.
        $step = DatabaseMigrations::migrate('DoctrineMigrations\Version20261101000003');
        self::assertSame(0, $step->exitCode, $step->output);
        $this->assertTableGone('access_denials');
        $this->assertTablePresent('document_chunks');

        // Step 3: down to 20261101000002 — chunks (derived artifacts) go.
        $step = DatabaseMigrations::migrate('DoctrineMigrations\Version20261101000002');
        self::assertSame(0, $step->exitCode, $step->output);
        $this->assertTableGone('document_chunks');
        $this->assertTablePresent('documents');
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM documents'), 'The document itself must survive the chunks downgrade.');

        // Step 4: down to 20261101000001 — documents go, tenancy stays.
        $step = DatabaseMigrations::migrate('DoctrineMigrations\Version20261101000001');
        self::assertSame(0, $step->exitCode, $step->output);
        $this->assertTableGone('documents');
        $this->assertTablePresent('tenants');
        self::assertSame(
            1,
            $this->scalarInt('SELECT COUNT(*) FROM users WHERE tenant_id = ?', [self::TENANT_A]),
            'The user row keeps its tenancy at this step.',
        );

        // Step 5: down to the M1 level — the tenancy columns and table go,
        // and the M1 user row itself survives (M1 reversibility contract).
        $step = DatabaseMigrations::migrate('DoctrineMigrations\Version20261025000002');
        self::assertSame(0, $step->exitCode, $step->output);
        $this->assertTableGone('tenants');
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM users'), 'The user row must survive the M2 downgrade (M1 shape).');

        // Re-up everything.
        $reup = DatabaseMigrations::migrate();
        self::assertSame(0, $reup->exitCode, $reup->output);
        $this->assertHnswIndexPresent();
    }

    /**
     * AC-14, final step: the re-applied schema serves the REAL pipeline.
     * Submits through the application use case, consumes the queued task
     * through the real messenger consume command, and asserts the
     * completed state with derived artifacts.
     */
    public function testPipelineSmokeOnReappliedSchema(): void
    {
        $reset = DatabaseMigrations::migrate('first');
        self::assertSame(0, $reset->exitCode, $reset->output);
        $up = DatabaseMigrations::migrate();
        self::assertSame(0, $up->exitCode, $up->output);

        // Actor rows: identity is operator-provided data, not app-created.
        RawSchemaFixtures::seedTenant($this->connection, self::TENANT_A, 'smoke');
        RawSchemaFixtures::seedUser($this->connection, self::USER_A, self::TENANT_A, 'smoke@example.com');

        $actor = new Actor(self::USER_A, self::TENANT_A);

        // Submit through the real use case.
        $submit = self::getContainer()->get(SubmitDocument::class);

        $result = ($submit)($actor, 'smoke.txt', 'text/plain', 'smoke test document body');

        self::assertSame('pending', $result->status);

        // Exactly one durable queue row before any worker ran (R6).
        self::assertSame(
            1,
            $this->scalarInt("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'ingestion'"),
            'The task row must be durable immediately after the submission transaction.',
        );

        // Consume through the real worker code path.
        $consume = self::consumeOne();
        self::assertSame(0, $consume->exitCode, "messenger:consume failed:\n{$consume->output}");

        // Status and artifacts on the re-applied schema.
        $getDocument = self::getContainer()->get(GetDocument::class);
        $view = ($getDocument)($actor, $result->documentId);

        self::assertSame('completed', $view->status);
        self::assertNull($view->reasonCode);

        $artifactsUseCase = self::getContainer()->get(GetDocumentArtifacts::class);
        $artifacts = ($artifactsUseCase)($actor, $result->documentId);

        self::assertNotEmpty($artifacts->chunks);
        self::assertSame(
            'smoke test document body',
            \implode('', \array_map(static fn ($c) => $c->text, $artifacts->chunks)),
        );
    }

    /**
     * Runs the real messenger:consume command once (bounded).
     */
    private static function consumeOne(): ConsoleResult
    {
        $kernel = self::bootFreshKernel();

        try {
            $application = new Application($kernel);
            $application->setAutoExit(false);

            $tester = new CommandTester($application->find('messenger:consume'));
            $exitCode = $tester->execute([
                'receivers' => ['async_ingestion'],
                '--limit' => '10',
                '--time-limit' => '30',
                '--sleep' => '0',
            ], ['capture_stderr_separately' => true]);

            return new ConsoleResult($tester->getDisplay().$tester->getErrorOutput(), $exitCode);
        } finally {
            $kernel->shutdown();
        }
    }

    private static function bootFreshKernel(): KernelInterface
    {
        $kernel = new Kernel('test', true);
        $kernel->boot();

        return $kernel;
    }

    /**
     * @param array<int<0, max>|string, mixed> $params
     */
    private function scalarInt(string $sql, array $params = []): int
    {
        $value = [] === $params
            ? $this->connection->fetchOne($sql)
            : $this->connection->fetchOne($sql, $params);
        \assert(\is_numeric($value));

        return (int) $value;
    }

    private function assertTablePresent(string $table): void
    {
        self::assertNotNull(
            $this->connection->fetchOne(\sprintf('SELECT to_regclass(%s)', $this->connection->quote($table))),
            \sprintf('The %s table must be present.', $table),
        );
    }

    private function assertTableGone(string $table): void
    {
        self::assertNull(
            $this->connection->fetchOne(\sprintf('SELECT to_regclass(%s)', $this->connection->quote($table))),
            \sprintf('The %s table must be gone at this migration step.', $table),
        );
    }

    private function assertHnswIndexPresent(): void
    {
        $index = $this->connection->fetchOne(
            "SELECT i.relname FROM pg_index x
             JOIN pg_class c ON c.oid = x.indrelid
             JOIN pg_class i ON i.oid = x.indexrelid
             JOIN pg_am am ON am.oid = i.relam
             WHERE c.relname = 'document_chunks' AND am.amname = 'hnsw'",
        );

        self::assertNotNull($index, 'The HNSW index on document_chunks must exist after up().');
    }

    /**
     * Builds a vector(1536) text literal from the given leading values.
     *
     * @param list<float|int> $leading
     */
    private function literal1536(array $leading): string
    {
        return '['.\implode(',', [...$leading, ...\array_fill(0, 1536 - \count($leading), 0)]).']';
    }
}
