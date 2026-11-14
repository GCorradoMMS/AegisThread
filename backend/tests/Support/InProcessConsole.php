<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support;

use AegisThread\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * A fresh kernel booted under env overrides, with its restore-on-shutdown.
 */
final class BootedKernel
{
    /**
     * @param array<string, string|null> $previousEnv
     */
    public function __construct(
        public readonly KernelInterface $kernel,
        private readonly array $previousEnv,
    ) {
    }

    public function shutdown(): void
    {
        $this->kernel->shutdown();

        foreach ($this->previousEnv as $name => $old) {
            if (null === $old) {
                \putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                InProcessConsole::setAll($name, $old);
            }
        }
    }
}

/**
 * Runs console commands through a FRESH kernel in-process — the real
 * worker code path (messenger:consume) without a second process.
 *
 * Env overrides: applied before the kernel boots and restored after the
 * run, so a test can drive the operator-configurable INGESTION_* knobs
 * (the %env()% processors resolve them lazily at first use — inside the
 * run). Uses putenv + $_ENV + $_SERVER together, covering every source
 * Symfony's env resolution reads.
 */
final class InProcessConsole
{
    /**
     * @param array<string, list<string>|string> $arguments command arguments/options
     * @param array<string, string>              $env       environment overrides for the run
     */
    public static function run(string $commandName, array $arguments = [], array $env = []): ConsoleResult
    {
        $previous = self::applyEnv($env);
        $kernel = new Kernel('test', true);
        $kernel->boot();

        try {
            return self::runOn($kernel, $commandName, $arguments);
        } finally {
            $kernel->shutdown();
            self::restoreEnv($previous);
        }
    }

    /**
     * Runs a console command on an ALREADY-BOOTED kernel in-process — the
     * container the caller prepared (e.g. a container-swapped repository)
     * is the container the command runs against. The caller owns the
     * kernel lifecycle (no shutdown here).
     *
     * @param array<string, list<string>|string|null> $arguments command arguments/options
     */
    public static function runOn(KernelInterface $kernel, string $commandName, array $arguments = []): ConsoleResult
    {
        $application = new Application($kernel);
        $application->setAutoExit(false);

        $tester = new CommandTester($application->find($commandName));
        $exitCode = $tester->execute($arguments, [
            'capture_stderr_separately' => true,
            'verbosity' => OutputInterface::VERBOSITY_VERBOSE,
        ]);

        return new ConsoleResult($tester->getDisplay().$tester->getErrorOutput(), $exitCode);
    }

    /**
     * A booted fresh kernel for direct container access under the same env
     * overrides as run(); the caller MUST call shutdown() when done.
     */
    /**
     * @param array<string, string> $env
     */
    public static function bootWithEnv(array $env = []): BootedKernel
    {
        $previous = self::applyEnv($env);
        $kernel = new Kernel('test', true);
        $kernel->boot();

        return new BootedKernel($kernel, $previous);
    }

    /**
     * @param array<string, string> $env
     *
     * @return array<string, string|null> previous values (null = unset)
     */
    private static function applyEnv(array $env): array
    {
        $previous = [];

        foreach ($env as $name => $value) {
            $old = \getenv($name);
            $previous[$name] = false === $old ? null : (string) $old;
            self::setAll($name, $value);
        }

        return $previous;
    }

    /**
     * @param array<string, string|null> $previous
     */
    private static function restoreEnv(array $previous): void
    {
        foreach ($previous as $name => $old) {
            if (null === $old) {
                \putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                self::setAll($name, $old);
            }
        }
    }

    public static function setAll(string $name, string $value): void
    {
        \putenv($name.'='.$value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}
