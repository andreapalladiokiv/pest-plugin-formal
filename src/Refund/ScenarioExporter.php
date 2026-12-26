<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;
use Pest\Formal\Lean\ProcessRunner;
use RuntimeException;

/**
 * Exports deterministic replayable scenarios by running the Lean exporter,
 * which evaluates expected states with the refund model in
 * lean/Formal/Refund.lean.
  * @api
  */
final class ScenarioExporter
{
    public const int DEFAULT_STEPS = 8;

    public const int MAX_STEPS = 64;

    public function __construct(
        private readonly ProcessRunner $processes = new ProcessRunner(),
        private readonly ?string $projectDirectory = null,
        private readonly float $timeoutSeconds = 120.0,
    ) {}

    public function export(int $seed, int $steps = self::DEFAULT_STEPS): ScenarioFixture
    {
        return ScenarioFixture::fromJson($this->exportJson($seed, $steps));
    }

    public function exportJson(int $seed, int $steps = self::DEFAULT_STEPS): string
    {
        $this->validateArguments($seed, $steps);
        $projectDirectory = $this->projectDirectory ?? dirname(__DIR__, 2);
        $script = $projectDirectory . '/lean/Formal/Scenarios.lean';

        if (! is_file($script)) {
            throw new RuntimeException("Lean scenario exporter not found: {$script}");
        }

        $this->buildModel($projectDirectory);

        $outcome = $this->processes->run(
            ['lake', 'env', 'lean', '--run', $script, (string) $seed, (string) $steps],
            $projectDirectory,
            $this->timeoutSeconds,
        );

        if (! $outcome->successful()) {
            $details = $outcome->combinedOutput();
            throw new RuntimeException(
                'Lean scenario export failed' . ($details !== '' ? ": {$details}" : '.'),
            );
        }

        $json = trim($outcome->stdout);

        if ($json === '') {
            throw new RuntimeException('Lean scenario export produced no output.');
        }

        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            throw new RuntimeException('Lean scenario export produced invalid JSON.');
        }

        ScenarioFixture::fromArray($decoded);

        return $json . "\n";
    }

    private function buildModel(string $projectDirectory): void
    {
        $outcome = $this->processes->run(
            ['lake', 'build', 'Formal.Refund'],
            $projectDirectory,
            $this->timeoutSeconds,
        );

        if (! $outcome->successful()) {
            $details = $outcome->combinedOutput();

            throw new RuntimeException(
                'Lean refund model build failed' . ($details !== '' ? ": {$details}" : '.'),
            );
        }
    }

    private function validateArguments(int $seed, int $steps): void
    {
        if ($seed < 0) {
            throw new InvalidArgumentException('Seed must be non-negative.');
        }

        if ($steps < 1 || $steps > self::MAX_STEPS) {
            throw new InvalidArgumentException('Steps must be between 1 and ' . self::MAX_STEPS . '.');
        }
    }
}
