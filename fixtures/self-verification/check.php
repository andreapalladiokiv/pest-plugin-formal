#!/usr/bin/env php
<?php

declare(strict_types=1);

use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\SelfVerification\PhpSelfVerificationImplementation;
use Pest\Formal\SelfVerification\SelfVerificationAssignment;
use Pest\Formal\SelfVerification\SelfVerificationConformanceRunner;
use Pest\Formal\SelfVerification\SelfVerificationExporter;
use Pest\Formal\SelfVerification\SelfVerificationImplementation;
use Pest\Formal\SelfVerification\SelfVerificationReportingSample;
use Pest\Formal\SelfVerification\SelfVerificationTranslationSample;
use PestFormalFixture\SelfVerification\SampleContract;

$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';
require_once __DIR__ . '/SampleContract.php';

$mutant = getenv('SELF_VERIFICATION_MUTANT');
$mutant = is_string($mutant) && $mutant !== '' ? $mutant : 'none';

if ($mutant === 'skipped-theorem') {
    $project = __DIR__ . '/skipped-theorem';
    $manifest = $project . '/manifest.json';
    $command = [PHP_BINARY, $root . '/scripts/verify-self-theorems.php', '--manifest=' . $manifest, '--project=' . $project];
    $descriptors = [0 => STDIN, 1 => STDOUT, 2 => STDERR];
    $process = proc_open($command, $descriptors, $pipes, $root);

    if (! is_resource($process)) {
        fwrite(STDERR, "Unable to run independent manifest checker.\n");
        exit(2);
    }

    exit(proc_close($process));
}

$fixture = (new SelfVerificationExporter(projectDirectory: $root))->export();
$contract = (new MethodContractDiscovery())->discover(SampleContract::class, 'sub');

/** @var PropertySpecification $property */
$property = $fixture->translationSamples[2]->property();
$implementation = new PhpSelfVerificationImplementation($contract, $property);

if ($mutant === 'reversed-comparison') {
    $implementation = new class ($implementation) implements SelfVerificationImplementation {
        public function __construct(private readonly SelfVerificationImplementation $inner) {}

        public function translate(SelfVerificationTranslationSample $sample): string
        {
            return strtr($this->inner->translate($sample), [
                '≤' => '≥',
                '≥' => '≤',
                '<' => '>',
                '>' => '<',
            ]);
        }

        public function evaluate(SelfVerificationTranslationSample $sample, SelfVerificationAssignment $assignment): array
        {
            return $this->inner->evaluate($sample, $assignment);
        }

        public function report(SelfVerificationReportingSample $sample): string
        {
            return $this->inner->report($sample);
        }
    };
} elseif ($mutant === 'timeout-as-proven') {
    $implementation = new class ($implementation) implements SelfVerificationImplementation {
        public function __construct(private readonly SelfVerificationImplementation $inner) {}

        public function translate(SelfVerificationTranslationSample $sample): string
        {
            return $this->inner->translate($sample);
        }

        public function evaluate(SelfVerificationTranslationSample $sample, SelfVerificationAssignment $assignment): array
        {
            return $this->inner->evaluate($sample, $assignment);
        }

        public function report(SelfVerificationReportingSample $sample): string
        {
            $status = $this->inner->report($sample);

            return $status === 'timeout' ? 'proven' : $status;
        }
    };
} elseif ($mutant !== 'none') {
    fwrite(STDERR, "Unknown SELF_VERIFICATION_MUTANT: {$mutant}\n");
    exit(2);
}

$report = (new SelfVerificationConformanceRunner())->run($fixture, $implementation);
fwrite(STDOUT, $report->describe() . PHP_EOL);

exit($report->isSuccessful() ? 0 : 1);
