<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support\Messenger;

/**
 * Test-only message routed to async_ingestion by
 * config/packages/test/messenger_test.yaml — the vehicle for observing
 * the transport's retry/backoff behavior exactly (RetryBackoffConfigTest).
 */
final class AlwaysFailingTestMessage
{
}
