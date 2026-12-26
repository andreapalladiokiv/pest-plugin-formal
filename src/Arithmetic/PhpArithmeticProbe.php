<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

use JsonException;
use Pest\Formal\Support\TemporaryDirectory;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Runs native PHP arithmetic cases in a real PHP subprocess. Inputs and outputs
 * cross the process boundary as lossless decimal JSON strings.
  * @api
  */
final class PhpArithmeticProbe
{
    public readonly string $scriptPath;

    public function __construct(
        ?string $scriptPath = null,
        private readonly string $phpBinary = PHP_BINARY,
        private readonly float $timeoutSeconds = 60.0,
    ) {
        $this->scriptPath = $scriptPath ?? dirname(__DIR__, 2) . '/fixtures/php-semantics/arithmetic-probe.php';
    }

    /**
     * @param  list<ArithmeticBoundaryCase>  $cases
     * @return list<PhpArithmeticObservation>
     */
    public function observeBatch(array $cases): array
    {
        if (! is_file($this->scriptPath)) {
            throw new RuntimeException("Arithmetic probe script not found: {$this->scriptPath}");
        }

        if ($cases === []) {
            return [];
        }

        $temporary = TemporaryDirectory::create(null, 'pest-formal-arithmetic-probe-');

        try {
            $inputPath = $temporary->path() . DIRECTORY_SEPARATOR . 'cases.json';
            $payload = array_map(static fn(ArithmeticBoundaryCase $case): array => $case->toArray(), $cases);
            file_put_contents($inputPath, json_encode($payload, JSON_THROW_ON_ERROR));
            $process = new Process(
                [$this->phpBinary, $this->scriptPath, $inputPath],
                null,
                null,
                null,
                $this->timeoutSeconds,
            );
            $process->run();

            if (! $process->isSuccessful()) {
                throw new RuntimeException(
                    'Arithmetic probe failed: ' . trim($process->getErrorOutput() . ' ' . $process->getOutput()),
                );
            }

            try {
                $decoded = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new RuntimeException('Arithmetic probe returned invalid JSON: ' . $exception->getMessage(), 0, $exception);
            }

            if (! is_array($decoded) || ! array_is_list($decoded) || count($decoded) !== count($cases)) {
                throw new RuntimeException('Arithmetic probe returned an unexpected number of observations.');
            }

            return array_map(
                static fn(mixed $observation): PhpArithmeticObservation => PhpArithmeticObservation::fromArray(
                    is_array($observation) ? $observation : throw new RuntimeException('Arithmetic probe observation must be an object.'),
                ),
                $decoded,
            );
        } finally {
            $temporary->remove();
        }
    }

    public function observe(ArithmeticBoundaryCase $case): PhpArithmeticObservation
    {
        return $this->observeBatch([$case])[0];
    }
}
