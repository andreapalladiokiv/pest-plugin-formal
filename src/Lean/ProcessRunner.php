<?php

declare(strict_types=1);

namespace Pest\Formal\Lean;

use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * @internal
 */
final class ProcessRunner
{
    private const float POLL_INTERVAL_MICROSECONDS = 10_000.0;

    public function __construct(
        private readonly ExecutableFinder $executableFinder = new ExecutableFinder,
        private readonly bool $useProcessGroups = true,
    ) {}

    public function resolveExecutable(string $binary): ?string
    {
        if ($binary === '') {
            return null;
        }

        if (str_contains($binary, DIRECTORY_SEPARATOR) || (DIRECTORY_SEPARATOR === '\\' && str_contains($binary, '/'))) {
            return is_file($binary) && is_executable($binary) ? $binary : null;
        }

        return $this->executableFinder->find($binary);
    }

    /**
     * Runs a command without shell interpolation and kills the full process
     * group when the timeout expires.
     *
     * @param  list<string>  $command
     * @param  array<string, string|false>  $environment
     */
    public function run(array $command, string $cwd, float $timeoutSeconds, array $environment = []): ProcessOutcome
    {
        if ($command === []) {
            return new ProcessOutcome(false, false, null, '', '', 'Cannot run an empty command.');
        }

        $resolved = [];

        foreach ($command as $index => $argument) {
            if ($index === 0) {
                $executable = $this->resolveExecutable($argument);

                if ($executable === null) {
                    return new ProcessOutcome(false, false, null, '', '', "Executable not found: {$argument}");
                }

                $resolved[] = $executable;

                continue;
            }

            $resolved[] = $argument;
        }

        $setsid = null;

        if ($this->useProcessGroups && PHP_OS_FAMILY !== 'Windows') {
            $setsid = $this->resolveExecutable('setsid');
        }

        if ($setsid !== null) {
            $processCommand = [$setsid, ...$resolved];
        } else {
            $processCommand = $resolved;
        }

        $process = new Process($processCommand, $cwd, $environment, null, null);

        try {
            $process->start();
        } catch (ProcessStartFailedException|\RuntimeException $exception) {
            return new ProcessOutcome(false, false, null, '', '', $exception->getMessage());
        }

        $deadline = microtime(true) + $timeoutSeconds;
        $timedOut = false;

        while ($process->isRunning()) {
            if (microtime(true) >= $deadline) {
                $timedOut = true;

                break;
            }

            usleep((int) self::POLL_INTERVAL_MICROSECONDS);
        }

        if ($timedOut) {
            $this->terminate($process);
        }

        try {
            $exitCode = $process->wait();
        } catch (\Throwable) {
            $exitCode = $process->getExitCode();
        }

        return new ProcessOutcome(
            started: true,
            timedOut: $timedOut,
            exitCode: $timedOut ? null : $exitCode,
            stdout: $process->getOutput(),
            stderr: $process->getErrorOutput(),
            error: $timedOut ? "Process timed out after {$timeoutSeconds} seconds." : null,
        );
    }

    private function terminate(Process $process): void
    {
        $pid = $process->getPid();

        if ($pid !== null && function_exists('posix_kill')) {
            @posix_kill(-$pid, 9);
            @posix_kill($pid, 9);
        }

        $process->stop(0, 9);
    }
}
