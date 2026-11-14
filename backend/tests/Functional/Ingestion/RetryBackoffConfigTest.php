<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Ingestion;

use AegisThread\Tests\Support\IngestionDatabaseTestCase;
use AegisThread\Tests\Support\InProcessConsole;
use AegisThread\Tests\Support\Messenger\AlwaysFailingTestHandler;
use AegisThread\Tests\Support\Messenger\AlwaysFailingTestMessage;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The retry backoff is CONFIGURATION, not code (R7, ADR-0011 point 5):
 * observed EXACTLY through the real worker code path with an always-
 * failing test message (config/packages/test/messenger_test.yaml).
 *
 * The production ingestion message cannot serve this observation: its
 * terminal failures are persisted on the document and later deliveries
 * no-op by design (R5, R9) — so the transport-level retry count can only
 * be observed with a handler that fails every time.
 *
 * Each scenario boots its own fresh kernel with its own env values — the
 * %env()% processors resolve them lazily at first transport use — and
 * changes to the configuration change the observed behavior.
 */
#[Group('requires-db')]
final class RetryBackoffConfigTest extends IngestionDatabaseTestCase
{
    private const FAST_RETRY_ENV = [
        'INGESTION_RETRY_DELAY_MS' => '10',
        'INGESTION_RETRY_MULTIPLIER' => '1',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        AlwaysFailingTestHandler::$attempts = 0;
        AlwaysFailingTestHandler::$attemptMicrotimes = [];
    }

    public function testDefaultConfiguredRetriesAreObservedExactly(): void
    {
        $this->assertRetryBehavior(retryCount: 3, expectedAttempts: 4);
    }

    public function testChangedRetryConfigurationChangesTheObservedBehavior(): void
    {
        $this->assertRetryBehavior(retryCount: 1, expectedAttempts: 2);
    }

    public function testZeroRetriesMeansExactlyOneAttempt(): void
    {
        $this->assertRetryBehavior(retryCount: 0, expectedAttempts: 1);
    }

    /**
     * The multiplier axis, OBSERVED (not pinned): with the same initial
     * delay, multiplier 4.0 must expand the gaps between attempts while
     * multiplier 1.0 stays constant — the expanding last gap must exceed
     * the constant case's last gap.
     *
     * The delays are SECOND-scale on purpose: the transport stores
     * available_at with second precision and rounds every delayed row UP
     * to the next whole second (verified against the installed
     * symfony/doctrine-messenger Connection::send) — sub-second delays
     * would all quantize to ~1 s and the multiplier axis would be
     * invisible. With a 1000 ms initial delay the observed gaps are
     * ~1 s / ~4 s / ~16 s; loose bounds (a 2x floor per comparison) keep
     * the test flake-safe under CI load jitter.
     */
    public function testMultiplierGrowsTheObservedDelayBetweenAttempts(): void
    {
        $constantGaps = $this->gapsBetweenAttempts(multiplier: '1');
        $expandingGaps = $this->gapsBetweenAttempts(multiplier: '4');

        // retryCount=3 → exactly 4 attempts → 3 observed gaps.
        self::assertCount(3, $constantGaps);
        self::assertCount(3, $expandingGaps);

        // Sanity floor: the 1 s base delay is observable (not collapsed
        // to instant redelivery).
        self::assertGreaterThanOrEqual(0.9, $constantGaps[0]);

        // Expansion within one scenario: the last expanding gap (~16 s)
        // far exceeds the first (~1 s).
        self::assertGreaterThan(
            $expandingGaps[0] * 2,
            $expandingGaps[2],
            'Multiplier 4.0 must EXPAND the delays: gap 3 ≫ gap 1.',
        );

        // Exceeding the constant case: the last expanding gap (~16 s)
        // far exceeds the last constant gap (~1 s) — even at a 4x margin.
        self::assertGreaterThan(
            $constantGaps[2] * 4,
            $expandingGaps[2],
            'The multiplier=4 backoff must exceed the multiplier=1 backoff at the last gap.',
        );
    }

    /**
     * Boots the transport with retryCount=3 and the given multiplier,
     * runs an always-failing message to exhaustion through the real
     * worker, and returns the gaps between consecutive handler attempts
     * in seconds (what the backoff configuration produced). The initial
     * delay is 1000 ms — the second-precision available_at storage makes
     * sub-second delays unobservable (they round up to ~1 s regardless).
     *
     * @return list<float>
     */
    private function gapsBetweenAttempts(string $multiplier): array
    {
        $env = [
            'INGESTION_RETRY_COUNT' => '3',
            'INGESTION_RETRY_DELAY_MS' => '1000',
            'INGESTION_RETRY_MULTIPLIER' => $multiplier,
        ];

        // This scenario runs TWICE within one test (constant vs expanding
        // multiplier); exhausted tasks accumulate on the failure transport
        // across the runs. Clearing the queue rows keeps the per-scenario
        // absolute queue assertions exact.
        $this->connection->executeStatement('DELETE FROM messenger_messages');

        AlwaysFailingTestHandler::$attempts = 0;
        AlwaysFailingTestHandler::$attemptMicrotimes = [];

        $booted = InProcessConsole::bootWithEnv($env);

        try {
            $container = $booted->kernel->getContainer()->get('test.service_container');
            \assert($container instanceof \Symfony\Component\DependencyInjection\ContainerInterface);

            $bus = $container->get(MessageBusInterface::class);

            $bus->dispatch(new AlwaysFailingTestMessage());

            $consume = InProcessConsole::run('messenger:consume', [
                'receivers' => ['async_ingestion'],
                '--limit' => '6',
                '--time-limit' => '60',
                // --sleep is in SECONDS (verified against the installed
                // ConsumeMessagesCommand): the default 1 s poll interval
                // would quantize the observed gaps (10-160 ms delays) into
                // whole seconds and hide the backoff axis entirely. A
                // 10 ms poll keeps the observed gaps on the configured
                // delay scale (10 / 40 / 160 ms with multiplier 4).
                '--sleep' => '0.01',
            ], $env);
            self::assertSame(0, $consume->exitCode, "messenger:consume failed:\n{$consume->output}");

            self::assertSame(4, AlwaysFailingTestHandler::$attempts, 'Exactly 4 attempts for max_retries=3.');
            self::assertSame(0, $this->ingestionQueueCount());
            self::assertSame(1, $this->failedQueueCount());
        } finally {
            $booted->shutdown();
        }

        $times = AlwaysFailingTestHandler::attemptMicrotimes();
        $gaps = [];

        for ($i = 1, $n = \count($times); $i < $n; ++$i) {
            $gaps[] = $times[$i] - $times[$i - 1];
        }

        return $gaps;
    }

    private function assertRetryBehavior(int $retryCount, int $expectedAttempts): void
    {
        $booted = InProcessConsole::bootWithEnv(['INGESTION_RETRY_COUNT' => (string) $retryCount] + self::FAST_RETRY_ENV);

        try {
            $container = $booted->kernel->getContainer()->get('test.service_container');
            \assert($container instanceof \Symfony\Component\DependencyInjection\ContainerInterface);

            $bus = $container->get(MessageBusInterface::class);

            $bus->dispatch(new AlwaysFailingTestMessage());

            self::assertSame(1, $this->ingestionQueueCount());

            $consume = InProcessConsole::run('messenger:consume', [
                'receivers' => ['async_ingestion'],
                '--limit' => (string) ($expectedAttempts + 1),
                '--time-limit' => '60',
                '--sleep' => '1',
            ], ['INGESTION_RETRY_COUNT' => (string) $retryCount] + self::FAST_RETRY_ENV);

            self::assertSame(0, $consume->exitCode, "messenger:consume failed:\n{$consume->output}");

            self::assertSame(
                $expectedAttempts,
                AlwaysFailingTestHandler::$attempts,
                \sprintf(
                    'max_retries=%d must yield exactly %d handler attempts through the real worker.',
                    $retryCount,
                    $expectedAttempts,
                ),
            );

            // Exhausted retries land in the failure transport: not dropped,
            // not left in the ingestion queue (R8).
            self::assertSame(0, $this->ingestionQueueCount());
            self::assertSame(1, $this->failedQueueCount());
        } finally {
            $booted->shutdown();
        }
    }
}
