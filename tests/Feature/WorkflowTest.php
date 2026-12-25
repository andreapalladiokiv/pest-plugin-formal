<?php

declare(strict_types=1);

use Pest\Formal\Tests\Support\Tools;

it('keeps CI jobs, toolchain assertions, Z3 and package validation steps wired to real files', function (): void {
    $root = Tools::root();
    $workflow = (string) file_get_contents($root.'/.github/workflows/ci.yml');
    $composer = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($workflow)->toContain("on:\n  push:\n  pull_request:\n")
        ->not->toContain('  release-1.0:')
        ->not->toMatch('/^    if:/m');

    foreach ([
        'workflow-lint:',
        'php-and-lean:',
        'self-verification-independent:',
        'clean-consumer:',
        'quickstart-fixtures:',
        'refund-conformance:',
        'refund-history-example:',
        'integer-differential:',
        'domain-contracts:',
        'examples:',
        'compatibility-matrix:',
        'release-1-0:',
        'release-candidate:',
    ] as $job) {
        expect($workflow)->toContain('  '.$job);
    }

    foreach ([
        'composer validate --strict --no-interaction',
        'composer test:unit',
        'composer validate:manual',
        'php scripts/check-toolchain.php',
        '--project=fixtures/consumer',
        '--project=fixtures/quickstart/green',
        'z3-4.13.4-x64-glibc-2.35.zip',
        'FORMAL_Z3_BINARY',
        'php fixtures/smt/benchmark.php',
        'php fixtures/release-1.0/validate.php',
        'php scripts/verify-examples.php',
        'php scripts/check-toolchain.php --project=examples/ledger',
        'rhysd/actionlint/releases/download/v1.7.7',
        '023070a287cd8cccd71515fedc843f1985bf96c436b7effaecce67290e7e0757',
        '"$RUNNER_TEMP/actionlint-bin/actionlint" .github/workflows/ci.yml',
        "php: ['8.4', '8.5']",
        'Pest 5.4',
        'Lean v4.37.1',
    ] as $required) {
        expect($workflow)->toContain($required);
    }

    preg_match_all('/\bphp\s+([A-Za-z0-9_.\/-]+\.php)/', $workflow, $matches);

    foreach (array_unique($matches[1]) as $path) {
        if (! str_contains($path, '/')) {
            continue;
        }

        expect(is_file($root.'/'.$path))->toBeTrue("Workflow references missing PHP file: {$path}");
    }

    preg_match_all('/(?:^|\n)[ \t]*composer\s+([a-z][a-z0-9:_-]*)/', $workflow, $matches);
    $builtins = ['install', 'require', 'update', 'validate'];

    foreach (array_unique($matches[1]) as $command) {
        if (in_array($command, $builtins, true)) {
            continue;
        }

        expect(array_key_exists($command, $composer['scripts'] ?? []))
            ->toBeTrue("Workflow references undefined Composer script: {$command}");
    }
});
