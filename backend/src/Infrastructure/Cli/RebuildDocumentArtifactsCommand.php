<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Cli;

use AegisThread\Application\Ingestion\RebuildDocumentArtifacts;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * aegis:ingestion:rebuild-artifacts — the operator rebuild path (R17):
 * re-runs the SAME parse → chunk → embed → store pipeline over the
 * authoritative source content, for one document (--document=) or every
 * completed document across tenants (--all).
 *
 * Output discipline (NF3): identifiers, outcome labels, and extracted-
 * text LENGTHS only — never content.
 *
 * Per-document containment: a failing document becomes its own failure
 * outcome ('failed' / 'failed:<reason code>'); the run continues with the
 * remaining documents and exits non-zero when any failed.
 */
#[AsCommand(
    name: 'aegis:ingestion:rebuild-artifacts',
    description: 'Rebuilds derived document artifacts from the authoritative source content (R17).',
)]
final class RebuildDocumentArtifactsCommand extends Command
{
    public function __construct(
        private readonly RebuildDocumentArtifacts $rebuild,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('document', null, InputOption::VALUE_REQUIRED, 'Rebuild this document id only.')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Rebuild every completed document in every tenant.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $documentId = $input->getOption('document');
        $all = (bool) $input->getOption('all');

        if ((null !== $documentId) === $all) {
            $io->error('Choose exactly one scope: --document=<id> or --all.');

            return Command::FAILURE;
        }

        \assert(\is_string($documentId) || null === $documentId);

        $outcomes = ($this->rebuild)($documentId);

        if ([] === $outcomes) {
            $io->warning('No completed documents matched the requested scope.');

            return Command::SUCCESS;
        }

        $io->table(
            ['documentId', 'result', 'extractedTextLength'],
            \array_map(
                static fn ($outcome): array => [
                    $outcome->documentId,
                    $outcome->result,
                    null === $outcome->extractedTextLength ? '-' : (string) $outcome->extractedTextLength,
                ],
                $outcomes,
            ),
        );

        $failures = \array_values(\array_filter($outcomes, static fn ($outcome): bool => $outcome->isFailure()));

        if ([] !== $failures) {
            // Per-document containment: the run continued past the failing
            // documents; a non-zero exit makes them visible in automation.
            $io->warning(\sprintf('%d document(s) failed to rebuild; the remaining documents were processed.', \count($failures)));

            return Command::FAILURE;
        }

        $io->success(\sprintf('%d document(s) rebuilt.', \count($outcomes)));

        return Command::SUCCESS;
    }
}
