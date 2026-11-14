<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Ingestion;

use AegisThread\Tests\Support\IngestionDatabaseTestCase;
use AegisThread\Tests\Support\InProcessConsole;
use AegisThread\Tests\Support\Messenger\AlwaysFailingTestMessage;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The failure transport (R8): a task whose deliveries fail through every
 * retry ends in the `failed` queue — listed by messenger:failed:show,
 * never silently dropped, and NEVER auto-redelivered: consuming the
 * ingestion transport afterwards leaves the failed row exactly where it
 * is; only an operator action (messenger:failed:retry/remove) touches it.
 *
 * Design note (verified against the transport mechanics): the production
 * ingestion task converts terminal domain failures into durable document
 * state and ACKNOWLEDGES on redelivery (R5, R9) — such tasks therefore
 * do not land here; the failure transport receives tasks that fail on
 * EVERY delivery (persistent transient failures), which is the row an
 * operator must see.
 */
#[Group('requires-db')]
final class FailureTransportTest extends IngestionDatabaseTestCase
{
    public function testExhaustedTaskSitsInTheFailedQueueListedAndNeverAutoRedelivered(): void
    {
        $booted = InProcessConsole::bootWithEnv([
            'INGESTION_RETRY_COUNT' => '2',
            'INGESTION_RETRY_DELAY_MS' => '10',
            'INGESTION_RETRY_MULTIPLIER' => '1',
        ]);

        try {
            // The MessageBusInterface ALIAS is removed from the compiled
            // container; the test container resolves it via its private
            // service map (messenger.default_bus). Fetching the class off
            // the raw kernel container throws ServiceNotFoundException.
            $container = $booted->kernel->getContainer()->get('test.service_container');
            \assert($container instanceof \Symfony\Component\DependencyInjection\ContainerInterface);

            $bus = $container->get(MessageBusInterface::class);

            $bus->dispatch(new AlwaysFailingTestMessage());

            $consume = InProcessConsole::run('messenger:consume', [
                'receivers' => ['async_ingestion'],
                '--limit' => '5',
                '--time-limit' => '60',
                '--sleep' => '1',
            ], [
                'INGESTION_RETRY_COUNT' => '2',
                'INGESTION_RETRY_DELAY_MS' => '10',
                'INGESTION_RETRY_MULTIPLIER' => '1',
            ]);
            self::assertSame(0, $consume->exitCode, "messenger:consume failed:\n{$consume->output}");

            // Exhausted: the row moved OUT of ingestion and INTO failed.
            self::assertSame(0, $this->ingestionQueueCount());
            self::assertSame(1, $this->failedQueueCount());

            // Operator visibility: messenger:failed:show lists the task.
            $show = InProcessConsole::run('messenger:failed:show', ['--max' => '10']);
            self::assertSame(0, $show->exitCode, "messenger:failed:show failed:\n{$show->output}");
            self::assertStringContainsString(
                AlwaysFailingTestMessage::class,
                $show->output,
                'The failed task must be listed for the operator.',
            );
            $failedRow = $this->connection->fetchAssociative(
                "SELECT id, queue_name FROM messenger_messages WHERE queue_name = 'failed'",
            );
            self::assertNotFalse($failedRow);

            // No auto-redelivery: consuming the ingestion transport again
            // must not touch the failed row.
            $secondConsume = InProcessConsole::run('messenger:consume', [
                'receivers' => ['async_ingestion'],
                '--limit' => '5',
                '--time-limit' => '10',
                '--sleep' => '1',
            ]);
            self::assertSame(0, $secondConsume->exitCode);

            $stillThere = $this->connection->fetchAssociative(
                'SELECT id FROM messenger_messages WHERE id = ?',
                [$failedRow['id']],
            );
            self::assertNotFalse($stillThere, 'The failed row must not be auto-redelivered or removed.');

            // Nothing auto-re-executed: the failed row is still listed and
            // the ingestion queue stayed empty (no redelivery happened).
            $listAgain = InProcessConsole::run('messenger:failed:show', ['--max' => '10']);
            self::assertSame(0, $listAgain->exitCode);
            self::assertStringContainsString(AlwaysFailingTestMessage::class, $listAgain->output);
            self::assertSame(0, $this->ingestionQueueCount());

            // The failed row's payload carries the message class reference
            // (serialized identifier DTO, R10) — no content ever rides the
            // failure transport for these payloads.
            $row = $this->connection->fetchAssociative(
                'SELECT body, headers FROM messenger_messages WHERE id = ?',
                [$failedRow['id']],
            );
            self::assertIsArray($row);
            self::assertIsString($row['body']);
            // PhpSerializer stores addslashes(serialize($envelope)): every
            // backslash in the class name is ESCAPED in the stored body —
            // the escaped form is what a raw-body scan must look for.
            self::assertStringContainsString(
                \addslashes(AlwaysFailingTestMessage::class),
                $row['body'],
                'The failed row body carries the (escaped) message class reference.',
            );

            // The thrown exception class travels WITH the row — that is
            // what messenger:failed:show's reason display derives from.
            // Location note (verified against the installed transport):
            // PhpSerializer stores the stamps serialized INSIDE the
            // envelope body; the headers column stays the transport's
            // empty '[]' (PhpSerializer::encode returns no headers).
            self::assertSame('[]', $row['headers'], 'PhpSerializer transport rows carry no headers JSON.');
            self::assertStringContainsString(\RuntimeException::class, $row['body'], 'The reason class must survive into the failed row (the ErrorDetailsStamp inside the envelope body is what messenger:failed:show derives its reason from).');
            $reasonShow = InProcessConsole::run('messenger:failed:show', ['--max' => '10']);
            self::assertSame(0, $reasonShow->exitCode);
            // The operator-visible table shows the exception MESSAGE as the
            // reason — the exception CLASS is carried by the row itself
            // (asserted above; verified against the installed
            // FailedMessagesShowCommand: the list never renders the class,
            // even at -vv, which only unlocks the {id} details view).
            self::assertStringContainsString('always-failing test message', $reasonShow->output, 'The operator-visible reason carries the exception message.');
        } finally {
            $booted->shutdown();
        }
    }
}
