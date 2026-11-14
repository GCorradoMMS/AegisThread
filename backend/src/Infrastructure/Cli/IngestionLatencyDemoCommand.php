<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Cli;

use AegisThread\Application\Ingestion\Actor;
use AegisThread\Application\Ingestion\GetDocument;
use AegisThread\Application\Ingestion\SubmitDocument;
use AegisThread\Domain\Ingestion\DocumentStatus;
use AegisThread\Domain\Tenant\Tenant;
use AegisThread\Domain\Tenant\TenantId;
use AegisThread\Domain\Tenant\TenantRepository;
use AegisThread\Domain\User\User;
use AegisThread\Domain\User\UserRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * aegis:ingestion:latency-demo — the NF1 reference-stack demonstration:
 * submits ≥20 documents spanning sizes (largest ≈ the configured
 * maxDocumentBytes, default ~50 MB), polls their ingestion state, writes a
 * per-document CSV, prints a summary, and FAILS unless ≥95 % of the
 * documents completed within the configured timeout (default 300 s).
 *
 * Operator data: the demo ensures its tenant and user rows exist
 * (identifiers below; overridable via options) — identity is operator
 * data, not app-created (provisional identity, OQ-16 open).
 *
 * Output discipline (NF3): identifiers, sizes, timings — never content.
 * The per-document CSV carries a reasonCode column and the summary names
 * every failed document with its persisted reason code (AC-2: outliers
 * fail with reason codes).
 *
 * The command raises its own memory limit: a ~50 MB body passes through
 * several copies during submission; this is a CLI-only demonstration
 * budget, not a claim about any other runtime.
 */
#[AsCommand(
    name: 'aegis:ingestion:latency-demo',
    description: 'Submits documents across a size span, polls ingestion, and asserts the completion-time share (NF1).',
)]
final class IngestionLatencyDemoCommand extends Command
{
    /** The demo user seeded under the default tenant (operator data). */
    private const DEMO_USER_ID = '00000000-0000-4000-8000-000000000001';

    /**
     * Mirrors Version20261101000001::DEFAULT_TENANT_ID (the migrations are
     * not PSR-4 autoloadable, so the constant is mirrored — the same
     * precedent as RawSchemaFixtures in the test support).
     */
    private const DEMO_TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private const DEFAULT_MIN_BYTES = 1024;

    private const DEFAULT_MAX_BYTES = 52428800;

    private const DEFAULT_DOCUMENTS = 20;

    private const DEFAULT_TIMEOUT_SECONDS = 300;

    private const WITHIN_SHARE_MINIMUM = 0.95;

    public function __construct(
        private readonly SubmitDocument $submitDocument,
        private readonly GetDocument $getDocument,
        private readonly TenantRepository $tenants,
        private readonly UserRepository $users,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('documents', null, InputOption::VALUE_REQUIRED, 'Number of documents (≥ 20 per NF1).', (string) self::DEFAULT_DOCUMENTS)
            ->addOption('min-bytes', null, InputOption::VALUE_REQUIRED, 'Smallest document size in bytes.', (string) self::DEFAULT_MIN_BYTES)
            ->addOption('max-bytes', null, InputOption::VALUE_REQUIRED, 'Largest document size in bytes.', (string) self::DEFAULT_MAX_BYTES)
            ->addOption('timeout-seconds', null, InputOption::VALUE_REQUIRED, 'Per-document completion budget in seconds.', (string) self::DEFAULT_TIMEOUT_SECONDS)
            ->addOption('poll-interval-seconds', null, InputOption::VALUE_REQUIRED, 'Polling interval in seconds.', '1')
            ->addOption('csv', null, InputOption::VALUE_REQUIRED, 'CSV output path.', 'var/ingestion-latency.csv')
            ->addOption('tenant-id', null, InputOption::VALUE_REQUIRED, 'Tenant id to demo under (ensured to exist).', self::DEMO_TENANT_ID)
            ->addOption('user-id', null, InputOption::VALUE_REQUIRED, 'User id to submit as (ensured to exist).', self::DEMO_USER_ID);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // CLI-only demonstration budget for the ~50 MB bodies (see docblock).
        if ('-1' !== \ini_get('memory_limit')) {
            \ini_set('memory_limit', '1G');
        }

        $count = $this->positiveIntOption($input, 'documents');
        $minBytes = $this->positiveIntOption($input, 'min-bytes');
        $maxBytes = $this->positiveIntOption($input, 'max-bytes');
        $timeoutSeconds = $this->positiveIntOption($input, 'timeout-seconds');
        $pollInterval = $this->positiveIntOption($input, 'poll-interval-seconds');

        $csvPath = $this->stringOption($input, 'csv');
        $tenantIdOption = $this->stringOption($input, 'tenant-id');
        $userId = $this->stringOption($input, 'user-id');

        if ($count < 20) {
            $io->error('NF1 requires at least 20 documents.');

            return Command::FAILURE;
        }

        if ($minBytes > $maxBytes) {
            $io->error('--min-bytes must not exceed --max-bytes.');

            return Command::FAILURE;
        }

        $actor = $this->ensureActor($tenantIdOption, $userId, $io);

        $sizes = $this->sizeSpan($count, $minBytes, $maxBytes);

        $io->section('Submission');
        $submittedAt = [];
        $documentIds = [];
        $submissionStart = \microtime(true);

        foreach ($sizes as $index => $sizeBytes) {
            $result = ($this->submitDocument)(
                $actor,
                \sprintf('latency-demo-%02d.txt', $index),
                'text/plain',
                $this->demoContent($sizeBytes),
            );
            $documentIds[] = $result->documentId;
            $submittedAt[$result->documentId] = \microtime(true);
            $io->text(\sprintf(
                '[%2d/%d] %s %s (%d bytes)',
                $index + 1,
                $count,
                $result->documentId,
                $result->status,
                $sizeBytes,
            ));
        }

        $submissionSeconds = \microtime(true) - $submissionStart;
        $io->text(\sprintf('Submitted %d documents in %.1f s.', $count, $submissionSeconds));

        $io->section('Polling');
        $completedAt = [];
        $finalStatus = [];
        $reasonCode = [];
        $hardDeadline = $submissionStart + $submissionSeconds + $timeoutSeconds + 60.0;

        while (\count($finalStatus) < $count && \microtime(true) < $hardDeadline) {
            $changed = false;

            foreach ($documentIds as $documentId) {
                if (isset($finalStatus[$documentId])) {
                    continue;
                }

                $view = ($this->getDocument)($actor, $documentId);

                if (\in_array($view->status, [DocumentStatus::Completed->value, DocumentStatus::Failed->value], true)) {
                    $finalStatus[$documentId] = $view->status;
                    $reasonCode[$documentId] = $view->reasonCode;
                    $completedAt[$documentId] = \microtime(true);
                    $changed = true;
                    $io->text(\sprintf(
                        '%s -> %s (%.1f s)',
                        $documentId,
                        $view->status,
                        $completedAt[$documentId] - $submittedAt[$documentId],
                    ));
                }
            }

            if (!$changed) {
                \sleep($pollInterval);
            }
        }

        $latencies = [];
        $within = 0;
        $failed = 0;
        $pending = 0;

        foreach ($documentIds as $documentId) {
            if (!isset($finalStatus[$documentId])) {
                ++$pending;

                continue;
            }

            if (DocumentStatus::Failed->value === $finalStatus[$documentId]) {
                ++$failed;

                continue;
            }

            $latency = $completedAt[$documentId] - $submittedAt[$documentId];
            $latencies[$documentId] = $latency;

            if ($latency <= $timeoutSeconds) {
                ++$within;
            }
        }

        $this->writeCsv($csvPath, $documentIds, $sizes, $submittedAt, $completedAt, $finalStatus, $reasonCode);
        $io->newLine();
        $io->text(\sprintf('CSV written: %s', $csvPath));

        $share = $within / $count;

        $io->section('Summary');
        $io->table(
            ['metric', 'value'],
            [
                ['documents', (string) $count],
                ['completed', (string) \count($latencies)],
                ['failed', (string) $failed],
                ['still pending', (string) $pending],
                ['within budget (≤'.$timeoutSeconds.' s)', \sprintf('%d (%.1f%%)', $within, $share * 100)],
                ['required share', \sprintf('%.1f%%', self::WITHIN_SHARE_MINIMUM * 100)],
                ['min / median / p95 / max s', $this->latencySpread($latencies)],
            ],
        );

        // Failed outliers carry their machine-readable reason (AC-2): the
        // summary names every failed document with its persisted code.
        foreach ($documentIds as $documentId) {
            if (DocumentStatus::Failed->value === ($finalStatus[$documentId] ?? '')) {
                $io->text(\sprintf(
                    'failed: %s reason=%s',
                    $documentId,
                    $reasonCode[$documentId] ?? 'unknown',
                ));
            }
        }

        if ($share >= self::WITHIN_SHARE_MINIMUM) {
            $io->success(\sprintf('PASS: %.1f%% of the documents completed within %d s.', $share * 100, $timeoutSeconds));

            return Command::SUCCESS;
        }

        $io->error(\sprintf(
            'FAIL: only %.1f%% of the documents completed within %d s (required: %.1f%%).',
            $share * 100,
            $timeoutSeconds,
            self::WITHIN_SHARE_MINIMUM * 100,
        ));

        return Command::FAILURE;
    }

    /**
     * Geometric span from the smallest to the largest size — the largest
     * document is EXACTLY maxBytes (the "~50 MB body" case must occur).
     *
     * @return list<int>
     */
    private function sizeSpan(int $count, int $minBytes, int $maxBytes): array
    {
        $sizes = [];

        for ($i = 0; $i < $count; ++$i) {
            $ratio = $count > 1 ? $i / ($count - 1) : 1.0;
            $sizes[] = max(1, (int) \round($minBytes * ($maxBytes / $minBytes) ** $ratio));
        }

        $sizes[$count - 1] = $maxBytes;

        return \array_values($sizes);
    }

    /**
     * Deterministic demo content of exactly the requested byte size (the
     * payload is demo data; its pattern carries no information).
     */
    private function demoContent(int $sizeBytes): string
    {
        $pattern = 'AegisThread latency demo payload. ';

        return \substr(\str_repeat($pattern, (int) \ceil($sizeBytes / \strlen($pattern))), 0, $sizeBytes);
    }

    /**
     * Ensures the operator-data rows exist and returns the demo actor.
     * The aggregates are constructed with the OPERATOR ids on purpose:
     * identity is operator data, not app-generated (the factories assign
     * fresh UUIDs, which is not what an ensure-then-reference flow needs).
     */
    private function ensureActor(string $tenantIdOption, string $userId, SymfonyStyle $io): Actor
    {
        $tenantId = '' !== $tenantIdOption ? $tenantIdOption : self::DEMO_TENANT_ID;

        if (null === $this->tenants->findById(new TenantId($tenantId))) {
            $this->tenants->add(new Tenant($tenantId, 'latency-demo tenant'));
            $io->text(\sprintf('Ensured tenant %s.', $tenantId));
        }

        if (null === $this->users->findById($userId)) {
            $this->users->save(new User($userId, 'latency-demo@example.com', $tenantId));
            $io->text(\sprintf('Ensured user %s.', $userId));
        }

        return new Actor($userId, $tenantId);
    }

    private function positiveIntOption(InputInterface $input, string $name): int
    {
        $raw = $input->getOption($name);
        \assert(\is_string($raw));

        $value = \filter_var($raw, \FILTER_VALIDATE_INT);

        if (false === $value || $value < 1) {
            throw new \InvalidArgumentException(\sprintf('Option --%s must be a positive integer.', $name));
        }

        return $value;
    }

    private function stringOption(InputInterface $input, string $name): string
    {
        $raw = $input->getOption($name);
        \assert(\is_string($raw));

        return $raw;
    }

    /**
     * @param array<string, float> $latencies
     */
    private function latencySpread(array $latencies): string
    {
        if ([] === $latencies) {
            return '-';
        }

        $sorted = \array_values($latencies);
        \sort($sorted);

        return \sprintf(
            '%.1f / %.1f / %.1f / %.1f',
            $sorted[0],
            $sorted[(int) \floor((\count($sorted) - 1) / 2)],
            $sorted[(int) \floor(0.95 * (\count($sorted) - 1))],
            $sorted[\count($sorted) - 1],
        );
    }

    /**
     * @param list<string>               $documentIds
     * @param list<int>                  $sizes
     * @param array<string, float>       $submittedAt
     * @param array<string, float>       $completedAt
     * @param array<string, string>      $finalStatus
     * @param array<string, string|null> $reasonCode
     */
    private function writeCsv(
        string $path,
        array $documentIds,
        array $sizes,
        array $submittedAt,
        array $completedAt,
        array $finalStatus,
        array $reasonCode,
    ): void {
        $directory = \dirname($path);

        if (!\is_dir($directory)) {
            // 0775 (umask still applies): the demo runs as the container
            // user; a world-writable directory is not needed for output.
            \mkdir($directory, 0o775, true);
        }

        $handle = \fopen($path, 'w');

        if (false === $handle) {
            throw new \RuntimeException(\sprintf('Cannot open CSV file "%s".', $path));
        }

        \fputcsv($handle, ['documentId', 'sizeBytes', 'status', 'reasonCode', 'submittedAt', 'completedAt', 'latencySeconds']);

        foreach ($documentIds as $index => $documentId) {
            $completed = isset($completedAt[$documentId]) ? (string) $completedAt[$documentId] : '';

            \fputcsv($handle, [
                $documentId,
                (string) $sizes[$index],
                $finalStatus[$documentId] ?? 'pending',
                $reasonCode[$documentId] ?? '',
                (string) $submittedAt[$documentId],
                $completed,
                isset($completedAt[$documentId])
                    ? \sprintf('%.3f', $completedAt[$documentId] - $submittedAt[$documentId])
                    : '',
            ]);
        }

        \fclose($handle);
    }
}
