<?php

declare(strict_types=1);

use Pest\Formal\Tests\Support\Tools;

it('validates installation, first proof, counterexample replay and conformance in the clean manual fixture', function (): void {
    $workDirectory = Tools::root().'/build/tests/manual-fixture';
    $process = Tools::run([
        PHP_BINARY,
        Tools::root().'/fixtures/manual/validate.php',
        '--work-dir='.$workDirectory,
    ], Tools::root(), 300);
    $output = $process->getOutput().$process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);
    expect($output)->toContain('1.0 manual clean fixture validated for');
    expect($output)->toContain('installation, first proof, counterexample replay and conformance passed.');
    expect(is_file($workDirectory.'/project/vendor/bin/pest'))->toBeTrue();
    expect(is_file($workDirectory.'/project/vendor/bin/pest-formal'))->toBeTrue();
    expect(is_file($workDirectory.'/project/vendor/pest-plugins.json'))->toBeTrue();
});

it('documents the 1.0 manual, support policy, troubleshooting and metadata decisions', function (): void {
    $root = Tools::root();
    $composer = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    $license = (string) file_get_contents($root.'/LICENSE');

    expect($composer['name'])->toBe('sanchous98/pest-plugin-formal');
    expect($composer['license'])->toBe('MIT');
    expect($license)->toContain('MIT License');
    expect($composer['support']['issues'] ?? '')->toContain('pest-plugin-formal');
    expect($composer['support']['source'] ?? '')->toContain('pest-plugin-formal');
    expect($composer['scripts']['validate:manual'] ?? '')->toContain('fixtures/manual/validate.php');

    $manual = (string) file_get_contents($root.'/docs/manual.md');
    foreach ([
        '## 1. Requirements and installation',
        '## 2. First proof',
        '## 3. Counterexample replay',
        '## 4. Conformance examples',
        '## 5. Reports, manifests and CI',
        '## 6. Feature status: stable, experimental and deferred',
        '## 7. Validate the manual in a clean fixture',
        '## 8. Proof-claims and trusted computing base',
        'fixtures/manual/validate.php',
        'Packagist',
        'Z3',
        'source-extraction',
    ] as $expected) {
        expect($manual)->toContain($expected);
    }

    $policy = (string) file_get_contents($root.'/docs/support-policy.md');
    foreach ([
        '## Supported versions',
        '## Backward compatibility',
        '## Deprecation policy',
        '## Package metadata, license and ownership review',
        '## Experimental features (listed separately)',
        'MIT',
        '8.4',
        '8.5',
        'v4.37.1',
        'Pest 5.4',
        'sanchous98/pest-plugin-formal',
        'no-go',
    ] as $expected) {
        expect($policy)->toContain($expected);
    }

    $troubleshooting = (string) file_get_contents($root.'/docs/troubleshooting.md');
    foreach ([
        'missing_toolchain',
        'statement_mismatch',
        'disallowed_axiom',
        'sorryAx',
        'contradictory_assumptions',
        'unsupported',
        'invalid_specification',
        'stale_witness',
        'model_failure',
        'Replay:',
        'exit codes',
    ] as $expected) {
        expect($troubleshooting)->toContain($expected);
    }

    $contributing = (string) file_get_contents($root.'/CONTRIBUTING.md');
    expect($contributing)->toContain('## Contribution policy')->toContain('MIT license')->toContain('Never commit to `main`');
});
