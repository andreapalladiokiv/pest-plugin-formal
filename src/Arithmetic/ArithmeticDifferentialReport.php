<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

use Pest\Formal\Source\PhpTargetPlatform;
use RuntimeException;

/**
 * @api
 */
final readonly class ArithmeticDifferentialReport
{
    public const string FORMAT = 'pest-formal-arithmetic-discrepancies';

    public const int VERSION = 1;

    /**
     * @param  list<ArithmeticDiscrepancy>  $discrepancies
     * @param  list<string>  $excludedArithmetic
     */
    public function __construct(
        public PhpTargetPlatform $platform,
        public int $totalCases,
        public int $matchedCases,
        public array $discrepancies,
        public array $excludedArithmetic,
        public string $probeScript,
    ) {}

    public function isClean(): bool
    {
        return $this->totalCases > 0
            && $this->discrepancies === []
            && $this->matchedCases === $this->totalCases;
    }

    public function discrepancyCount(): int
    {
        return count($this->discrepancies);
    }

    /**
     * @return list<array{operation: string, left: string, right: string}>
     */
    public function replayCases(): array
    {
        $cases = [];

        foreach ($this->discrepancies as $discrepancy) {
            $cases[] = $discrepancy->case->toArray();
        }

        return $cases;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'target' => $this->platform->describe(),
            'totalCases' => $this->totalCases,
            'matchedCases' => $this->matchedCases,
            'discrepancyCount' => $this->discrepancyCount(),
            'excludedArithmetic' => $this->excludedArithmetic,
            'discrepancies' => array_map(
                static fn(ArithmeticDiscrepancy $discrepancy): array => $discrepancy->toArray(),
                $this->discrepancies,
            ),
            'replayCases' => $this->replayCases(),
        ];
    }

    public function toJson(): string
    {
        return json_encode(
            $this->toArray(),
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ) . "\n";
    }

    public function saveDiscrepancies(string $path): void
    {
        if (file_put_contents($path, $this->toJson()) === false) {
            throw new RuntimeException("Unable to save arithmetic discrepancies to {$path}.");
        }
    }

    public function replayCommand(string $discrepancyFile): string
    {
        return implode(' ', array_map(
            static fn(string $part): string => escapeshellarg($part),
            [PHP_BINARY, $this->probeScript, $discrepancyFile],
        ));
    }

    public function describe(): string
    {
        $lines = [
            sprintf(
                'Arithmetic differential: %d cases, %d matched, %d discrepancies (target %s)',
                $this->totalCases,
                $this->matchedCases,
                $this->discrepancyCount(),
                $this->platform->describe(),
            ),
        ];

        foreach ($this->discrepancies as $discrepancy) {
            $lines[] = 'Discrepancy: ' . $discrepancy->describe();
        }

        $lines[] = 'Excluded arithmetic: ' . implode('; ', $this->excludedArithmetic);

        return implode("\n", $lines);
    }
}
