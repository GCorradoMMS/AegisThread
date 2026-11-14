<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support\Messenger;

/**
 * Test-only handler that fails on EVERY delivery attempt, counting the
 * attempts it observed. In-process (same PHP process as the consuming
 * CommandTester run), so the counter is directly assertable: a transport
 * configured with max_retries=N must invoke the handler exactly N+1 times
 * before the task moves to the failure transport.
 *
 * Registered only in the test environment (config/packages/test/
 * messenger_test.yaml).
 */
final class AlwaysFailingTestHandler
{
    public static int $attempts = 0;

    /**
     * microtime(true) of every handler invocation, in order — the observed
     * retry backoff (RetryBackoffConfigTest asserts gaps between attempts,
     * not just their count). Read through the accessor so test-side type
     * inference follows the list<float> contract.
     *
     * @var list<float>
     */
    public static array $attemptMicrotimes = [];

    /**
     * @return list<float>
     */
    public static function attemptMicrotimes(): array
    {
        return self::$attemptMicrotimes;
    }

    public function __invoke(AlwaysFailingTestMessage $message): void
    {
        self::$attemptMicrotimes[] = \microtime(true);
        ++self::$attempts;

        throw new \RuntimeException('always-failing test message (attempt '.self::$attempts.')');
    }
}
