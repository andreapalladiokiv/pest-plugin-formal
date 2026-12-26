<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

use InvalidArgumentException;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Property\PropertyVerifier;
use Pest\Formal\Verification\TheoremVerifier;
use Throwable;

/**
 * Executes declarative checks and produces a versioned VerificationReport.
 * Required failures fail the report; optional failures are recorded without
 * failing the overall run; an empty selection has its own non-zero exit code.
 *
 * @api
 */
final class VerificationReportRunner
{
    private readonly PropertyVerifier $properties;

    public function __construct(
        private readonly TheoremVerifier $theorems = new TheoremVerifier(),
        ?PropertyVerifier $properties = null,
        private readonly ?string $cacheDirectory = null,
        private readonly bool $cacheEnabled = true,
    ) {
        $this->properties = $properties ?? new PropertyVerifier();
    }

    /**
     * @param  list<CheckDefinition>  $checks
     * @param  (callable(CheckDefinition): bool)|null  $selector
     * @param  array<string, mixed>  $selection
     */
    public function run(array $checks, ?callable $selector = null, array $selection = []): VerificationReport
    {
        $selected = $selector === null
            ? $checks
            : array_values(array_filter($checks, static fn(CheckDefinition $check): bool => $selector($check)));

        if ($selected === []) {
            return VerificationReport::fromChecks([], $selection);
        }

        $results = [];

        foreach ($selected as $check) {
            $results[] = $this->runCheck($check);
        }

        return VerificationReport::fromChecks($results, $selection);
    }

    public function runCheck(CheckDefinition $check): ReportCheck
    {
        $replay = new ReplayHint(
            $check->replayCommand ?? 'vendor/bin/pest-formal verify --filter=' . escapeshellarg($check->id),
            'Re-run with the same manifest, options and content-addressed cache.',
        );

        $evidenceKind = $check->kind === CheckKind::Property
            ? ReportEvidenceKind::ModelProof
            : ReportEvidenceKind::LeanProof;

        try {
            if ($check->kind === CheckKind::Theorem) {
                $project = new LeanProject(
                    directory: $check->projectDirectory,
                    module: $check->module,
                    leanBinary: $check->leanBinary,
                    lakeBinary: $check->lakeBinary,
                    timeoutSeconds: $check->timeoutSeconds ?? 120.0,
                    environment: $check->environment,
                );

                $result = $this->theorems->verify(
                    project: $project,
                    declaration: $check->declaration,
                    expectedProposition: $check->expectedProposition,
                    policy: $check->axiomPolicy,
                    timeoutSeconds: $check->timeoutSeconds,
                    cacheDirectory: $this->cacheDirectory,
                    cacheEnabled: $this->cacheEnabled,
                );

                return ReportCheck::fromVerificationResult(
                    $result,
                    $check->id,
                    $check->name,
                    $check->required,
                    $evidenceKind,
                    $replay,
                    ['kind' => CheckKind::Theorem->value, 'project' => $check->projectDirectory],
                );
            }

            if ($check->specPath === null || ! is_file($check->specPath)) {
                throw new InvalidArgumentException('Property specification file was not found.');
            }

            $property = require $check->specPath;

            if (! $property instanceof PropertySpecification) {
                throw new InvalidArgumentException('Property specification file must return a Pest\\Formal\\Dsl\\PropertySpecification.');
            }

            $result = $this->properties->verify(
                property: $property,
                timeoutSeconds: $check->timeoutSeconds,
                leanToolchain: $check->leanToolchain,
                cacheDirectory: $this->cacheDirectory,
                cacheEnabled: $this->cacheEnabled,
                policy: $check->axiomPolicy,
            );

            return ReportCheck::fromVerificationResult(
                $result,
                $check->id,
                $check->name,
                $check->required,
                $evidenceKind,
                $replay,
                ['kind' => CheckKind::Property->value, 'spec' => $check->specPath, 'property' => $property->name],
            );
        } catch (Throwable $exception) {
            $status = $exception instanceof InvalidArgumentException || $exception instanceof ParseException ? 'invalid_specification' : 'process_failure';

            return new ReportCheck(
                id: $check->id,
                name: $check->name,
                required: $check->required,
                status: $status,
                evidenceKind: $evidenceKind,
                passed: false,
                replay: $replay,
                message: $exception::class . ': ' . $exception->getMessage(),
                details: ['kind' => $check->kind->value, 'exception' => $exception::class],
            );
        }
    }
}
