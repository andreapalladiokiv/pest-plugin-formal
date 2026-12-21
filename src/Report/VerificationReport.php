<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

use InvalidArgumentException;

/**
 * Versioned, deterministic JSON/text verification report suitable for CI.
 *
 * Schema `pest-formal-report` version 1 is stable for the 1.0 release
 * candidate. Missing fields or a newer major schema version are rejected when
 * parsing instead of being silently guessed.
 *
 * @api
 */
final readonly class VerificationReport
{
    public const string SCHEMA = 'pest-formal-report';

    public const int VERSION = 1;

    /**
     * @param  list<ReportCheck>  $checks
     * @param  array<string, mixed>  $selection
     */
    public function __construct(
        public array $checks,
        public ReportExitCode $exitCode,
        public array $selection = [],
        public ?string $error = null,
    ) {}

    /**
     * @param  list<ReportCheck>  $checks
     * @param  array<string, mixed>  $selection
     */
    public static function fromChecks(array $checks, array $selection = []): self
    {
        if ($checks === []) {
            return new self([], ReportExitCode::EmptySelection, $selection, 'The selection matched no checks.');
        }

        foreach ($checks as $check) {
            if ($check->required && ! $check->passed) {
                return new self($checks, ReportExitCode::VerificationFailed, $selection);
            }
        }

        return new self($checks, ReportExitCode::Success, $selection);
    }

    /**
     * @param  array<string, mixed>  $selection
     */
    public static function error(string $message, array $selection = []): self
    {
        return new self([], ReportExitCode::UsageError, $selection, $message);
    }

    /**
     * @return array{total: int, passed: int, failed: int, requiredTotal: int, requiredPassed: int, requiredFailed: int, optionalTotal: int, optionalPassed: int, optionalFailed: int}
     */
    public function summary(): array
    {
        $summary = [
            'total' => count($this->checks),
            'passed' => 0,
            'failed' => 0,
            'requiredTotal' => 0,
            'requiredPassed' => 0,
            'requiredFailed' => 0,
            'optionalTotal' => 0,
            'optionalPassed' => 0,
            'optionalFailed' => 0,
        ];

        foreach ($this->checks as $check) {
            $summary[$check->passed ? 'passed' : 'failed']++;
            $bucket = $check->required ? 'required' : 'optional';
            $summary[$bucket.'Total']++;
            $summary[$bucket.($check->passed ? 'Passed' : 'Failed')]++;
        }

        return $summary;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'version' => self::VERSION,
            'status' => $this->exitCode->reportStatus(),
            'exitCode' => $this->exitCode->value,
            'summary' => $this->summary(),
            'selection' => $this->selection,
            'error' => $this->error,
            'checks' => array_map(static fn (ReportCheck $check): array => $check->toArray(), $this->checks),
        ];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    }

    public static function fromJson(string $json): self
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidArgumentException('Invalid report JSON: '.$exception->getMessage(), 0, $exception);
        }

        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Report JSON must decode to an object.');
        }

        return self::fromArray($decoded);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        if (($data['schema'] ?? null) !== self::SCHEMA) {
            throw new InvalidArgumentException('Unsupported report schema.');
        }

        if (($data['version'] ?? null) !== self::VERSION) {
            throw new InvalidArgumentException('Unsupported report version; expected '.self::VERSION.'.');
        }

        $exitCode = is_int($data['exitCode'] ?? null) ? ReportExitCode::tryFrom($data['exitCode']) : null;
        $checksData = $data['checks'] ?? null;
        $selection = $data['selection'] ?? [];
        $error = $data['error'] ?? null;

        if ($exitCode === null || ! is_array($checksData) || ! is_array($selection) || ($error !== null && ! is_string($error))) {
            throw new InvalidArgumentException('Report JSON is missing required fields.');
        }

        $checks = [];

        foreach ($checksData as $checkData) {
            if (! is_array($checkData)) {
                throw new InvalidArgumentException('Report check must be an object.');
            }

            $check = ReportCheck::fromArray($checkData);

            if ($check === null) {
                throw new InvalidArgumentException('Report check is malformed.');
            }

            $checks[] = $check;
        }

        return new self($checks, $exitCode, $selection, $error);
    }

    public function describe(): string
    {
        $summary = $this->summary();
        $lines = [
            'Report schema: '.self::SCHEMA.' v'.self::VERSION,
            'Status: '.$this->exitCode->reportStatus(),
            'Exit code: '.$this->exitCode->value.' ('.$this->exitCode->describe().')',
            sprintf(
                'Summary: total=%d passed=%d failed=%d requiredFailed=%d optionalFailed=%d',
                $summary['total'],
                $summary['passed'],
                $summary['failed'],
                $summary['requiredFailed'],
                $summary['optionalFailed'],
            ),
        ];

        if ($this->error !== null) {
            $lines[] = 'Error: '.$this->error;
        }

        foreach ($this->checks as $check) {
            $lines[] = '';
            $lines[] = $check->describe();
        }

        return implode("\n", $lines);
    }
}
