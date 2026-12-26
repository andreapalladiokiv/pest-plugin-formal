<?php

declare(strict_types=1);

namespace Pest\Formal\SelfVerification;

use Pest\Formal\Lean\ProcessRunner;
use RuntimeException;

/**
 * Exports deterministic self-verification samples by running the Lean model
 * exporter in `lean/Formal/SelfVerificationFixture.lean`.
  * @api
 */
final class SelfVerificationExporter
{
    public function __construct(
        private readonly ProcessRunner $processes = new ProcessRunner(),
        private readonly ?string $projectDirectory = null,
        private readonly float $timeoutSeconds = 120.0,
    ) {}

    public function export(): SelfVerificationFixture
    {
        return SelfVerificationFixture::fromJson($this->exportJson());
    }

    public function exportJson(): string
    {
        $projectDirectory = $this->projectDirectory ?? dirname(__DIR__, 2);
        $script = $projectDirectory . '/lean/Formal/SelfVerificationFixture.lean';

        if (! is_file($script)) {
            throw new RuntimeException("Lean self-verification exporter not found: {$script}");
        }

        $this->buildModel($projectDirectory);

        $outcome = $this->processes->run(
            ['lake', 'env', 'lean', '--run', $script],
            $projectDirectory,
            $this->timeoutSeconds,
        );

        if (! $outcome->successful()) {
            $details = $outcome->combinedOutput();

            throw new RuntimeException(
                'Lean self-verification export failed' . ($details !== '' ? ": {$details}" : '.'),
            );
        }

        $json = trim($outcome->stdout);

        if ($json === '') {
            throw new RuntimeException('Lean self-verification export produced no output.');
        }

        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            throw new RuntimeException('Lean self-verification export produced invalid JSON.');
        }

        SelfVerificationFixture::fromArray($decoded);

        return $json . "\n";
    }

    private function buildModel(string $projectDirectory): void
    {
        $outcome = $this->processes->run(
            ['lake', 'build', 'Formal.SelfVerification'],
            $projectDirectory,
            $this->timeoutSeconds,
        );

        if (! $outcome->successful()) {
            $details = $outcome->combinedOutput();

            throw new RuntimeException(
                'Lean self-verification model build failed' . ($details !== '' ? ": {$details}" : '.'),
            );
        }
    }
}
