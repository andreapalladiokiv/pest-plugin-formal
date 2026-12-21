<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

use InvalidArgumentException;
use Pest\Formal\Verification\AxiomPolicy;

/**
 * Loads a versioned `pest-formal-checks` manifest (version 1) into check
 * definitions. Relative paths resolve from the manifest directory so fixtures
 * and CI jobs can be relocated.
 *
 * @api
 */
final readonly class CheckManifest
{
    public const string SCHEMA = 'pest-formal-checks';

    public const int VERSION = 1;

    /**
     * @param  list<CheckDefinition>  $checks
     */
    public function __construct(
        public array $checks,
        public string $path,
        public string $directory,
    ) {}

    public static function loadFile(string $path): self
    {
        if (trim($path) === '' || ! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("Check manifest file not found: {$path}");
        }

        $contents = file_get_contents($path);

        if (! is_string($contents)) {
            throw new InvalidArgumentException("Unable to read check manifest: {$path}");
        }

        $resolved = realpath($path);
        $manifestPath = $resolved === false ? $path : $resolved;

        return self::fromJson($contents, dirname($manifestPath), $manifestPath);
    }

    public static function fromJson(string $json, string $directory, ?string $manifestPath = null): self
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidArgumentException('Invalid check manifest JSON: '.$exception->getMessage(), 0, $exception);
        }

        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Check manifest must decode to an object.');
        }

        if (($decoded['schema'] ?? null) !== self::SCHEMA) {
            throw new InvalidArgumentException('Unsupported check manifest schema; expected '.self::SCHEMA.'.');
        }

        if (($decoded['version'] ?? null) !== self::VERSION) {
            throw new InvalidArgumentException('Unsupported check manifest version; expected '.self::VERSION.'.');
        }

        $checksData = $decoded['checks'] ?? null;

        if (! is_array($checksData) || ! array_is_list($checksData)) {
            throw new InvalidArgumentException('Check manifest requires a checks list.');
        }

        $checks = [];
        $seenIds = [];

        foreach ($checksData as $index => $checkData) {
            if (! is_array($checkData)) {
                throw new InvalidArgumentException("Check at index {$index} must be an object.");
            }

            $id = self::optionalString($checkData, 'id', $index, $checksData) ?? self::optionalString($checkData, 'name', $index, $checksData) ?? 'check-'.($index + 1);
            $name = self::optionalString($checkData, 'name', $index, $checksData) ?? $id;

            if (isset($seenIds[$id])) {
                throw new InvalidArgumentException("Duplicate check id in manifest: {$id}");
            }

            $seenIds[$id] = true;
            $required = $checkData['required'] ?? true;

            if (! is_bool($required)) {
                throw new InvalidArgumentException("Check {$id}: required must be a boolean.");
            }

            $kindValue = $checkData['kind'] ?? CheckKind::Theorem->value;

            if (! is_string($kindValue)) {
                throw new InvalidArgumentException("Check {$id}: kind must be a string.");
            }

            $kind = CheckKind::tryFrom($kindValue);

            if ($kind === null) {
                throw new InvalidArgumentException("Check {$id}: unknown kind {$kindValue}; expected theorem or property.");
            }

            $timeout = self::timeout($checkData, $id);
            $axiomPolicy = self::axiomPolicy($checkData, $id);
            $environment = self::environment($checkData, $id);
            $replay = self::optionalString($checkData, 'replay', $index, $checksData);

            if ($replay === null && $manifestPath !== null) {
                $replay = sprintf(
                    'vendor/bin/pest-formal verify --manifest=%s --filter=%s',
                    escapeshellarg($manifestPath),
                    escapeshellarg($id),
                );
            }

            if ($kind === CheckKind::Theorem) {
                $project = self::requiredString($checkData, 'project', $id);
                $module = self::requiredString($checkData, 'module', $id);
                $declaration = self::requiredString($checkData, 'declaration', $id);
                $projectDirectory = self::resolvePath($directory, $project);

                if (! is_dir($projectDirectory)) {
                    throw new InvalidArgumentException("Check {$id}: Lean project directory does not exist: {$projectDirectory}");
                }

                $checks[] = new CheckDefinition(
                    id: $id,
                    name: $name,
                    required: $required,
                    kind: $kind,
                    projectDirectory: $projectDirectory,
                    module: $module,
                    declaration: $declaration,
                    expectedProposition: self::optionalString($checkData, 'expect', $index, $checksData),
                    timeoutSeconds: $timeout,
                    axiomPolicy: $axiomPolicy,
                    leanBinary: self::optionalString($checkData, 'leanBinary', $index, $checksData) ?? 'lean',
                    lakeBinary: self::optionalString($checkData, 'lakeBinary', $index, $checksData) ?? 'lake',
                    environment: $environment,
                    replayCommand: $replay,
                );
            } else {
                $spec = self::requiredString($checkData, 'spec', $id);
                $specPath = self::resolvePath($directory, $spec);

                if (! is_file($specPath)) {
                    throw new InvalidArgumentException("Check {$id}: property specification file does not exist: {$specPath}");
                }

                $checks[] = new CheckDefinition(
                    id: $id,
                    name: $name,
                    required: $required,
                    kind: $kind,
                    specPath: $specPath,
                    timeoutSeconds: $timeout,
                    axiomPolicy: $axiomPolicy,
                    leanToolchain: self::optionalString($checkData, 'leanToolchain', $index, $checksData),
                    environment: $environment,
                    replayCommand: $replay,
                );
            }
        }

        return new self($checks, $manifestPath ?? '<manifest>', $directory);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function requiredString(array $data, string $field, string $id): string
    {
        $value = $data[$field] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("Check {$id}: {$field} must be a non-empty string.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<mixed>  $allChecks
     */
    private static function optionalString(array $data, string $field, int $index, array $allChecks): ?string
    {
        if (! array_key_exists($field, $data)) {
            return null;
        }

        $value = $data[$field];

        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("Check at index {$index}: {$field} must be a non-empty string.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function timeout(array $data, string $id): ?float
    {
        if (! array_key_exists('timeout', $data)) {
            return null;
        }

        $timeout = $data['timeout'];

        if ((! is_int($timeout) && ! is_float($timeout)) || $timeout <= 0) {
            throw new InvalidArgumentException("Check {$id}: timeout must be a positive number.");
        }

        return (float) $timeout;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function axiomPolicy(array $data, string $id): ?AxiomPolicy
    {
        if (! array_key_exists('allowedAxioms', $data)) {
            return null;
        }

        $axioms = $data['allowedAxioms'];

        if (! is_array($axioms) || ! array_is_list($axioms)) {
            throw new InvalidArgumentException("Check {$id}: allowedAxioms must be a list of strings.");
        }

        foreach ($axioms as $axiom) {
            if (! is_string($axiom) || trim($axiom) === '') {
                throw new InvalidArgumentException("Check {$id}: allowedAxioms entries must be non-empty strings.");
            }
        }

        /** @var list<string> $axioms */
        return new AxiomPolicy($axioms);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string|false>
     */
    private static function environment(array $data, string $id): array
    {
        if (! array_key_exists('environment', $data)) {
            return [];
        }

        $environment = $data['environment'];

        if (! is_array($environment)) {
            throw new InvalidArgumentException("Check {$id}: environment must be an object of strings.");
        }

        $normalized = [];

        foreach ($environment as $key => $value) {
            if (! is_string($key) || $key === '' || (! is_string($value) && $value !== false)) {
                throw new InvalidArgumentException("Check {$id}: environment values must be strings or false.");
            }

            $normalized[$key] = $value;
        }

        return $normalized;
    }

    private static function resolvePath(string $directory, string $path): string
    {
        if (str_starts_with($path, DIRECTORY_SEPARATOR) || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1) {
            return $path;
        }

        return rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$path;
    }
}
