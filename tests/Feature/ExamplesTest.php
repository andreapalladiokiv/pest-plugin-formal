<?php

declare(strict_types=1);

use Pest\Formal\Tests\Support\Tools;

it('validates example metadata, locks, documentation index and CI wiring', function (): void {
    $root = Tools::root();
    $process = Tools::run([
        PHP_BINARY,
        $root.'/scripts/verify-examples.php',
    ], $root, 60);
    $output = $process->getOutput().$process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);
    foreach (['manual', 'refund', 'ledger', 'checkout', 'orders'] as $name) {
        expect($output)->toContain("Examples metadata OK: examples/{$name}");
    }
    expect($output)->toContain('Example metadata validation passed.');

    $readme = (string) file_get_contents($root.'/README.md');
    expect($readme)->toContain('## Examples')
        ->toContain('examples/manual/')
        ->toContain('examples/refund/')
        ->toContain('examples/ledger/')
        ->toContain('examples/checkout/')
        ->toContain('examples/orders/')
        ->toContain('scripts/verify-examples.php')
        ->toContain('docs/domain-contracts.md')
        ->toContain('docs/php-semantics.md')
        ->toContain('docs/expressions.md');

    foreach (['ledger', 'checkout', 'orders'] as $name) {
        $example = $root.'/examples/'.$name;
        expect(is_file($example.'/composer.json'))->toBeTrue($name);
        expect(is_file($example.'/composer.lock'))->toBeTrue($name);
        expect(is_file($example.'/README.md'))->toBeTrue($name);
        expect(glob($example.'/tests/*Test.php') ?: [])->not->toBeEmpty($name);

        $composer = json_decode((string) file_get_contents($example.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        expect($composer['require']['sanchous98/pest-plugin-formal'])->toBe('1.0.0', $name);
        expect($composer['require']['pestphp/pest'])->toBe('~5.4.0', $name);

        $lock = json_decode((string) file_get_contents($example.'/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
        $lockedPlugin = null;
        foreach ([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])] as $package) {
            if (($package['name'] ?? null) === 'sanchous98/pest-plugin-formal') {
                $lockedPlugin = $package;
            }
        }
        expect($lockedPlugin['version'] ?? null)->toBe('1.0.0', $name);
    }

    $composer = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    foreach (['/examples/ledger', '/examples/checkout', '/examples/orders'] as $excluded) {
        expect($composer['archive']['exclude'] ?? [])->toContain($excluded);
    }
    expect($composer['scripts']['validate:examples'] ?? '')->toContain('scripts/verify-examples.php --run --clean');

    $attributes = (string) file_get_contents($root.'/.gitattributes');
    foreach (['/examples/ledger export-ignore', '/examples/checkout export-ignore', '/examples/orders export-ignore'] as $line) {
        expect($attributes)->toContain($line);
    }

    $releaseValidation = (string) file_get_contents($root.'/fixtures/release-1.0/validate.php');
    foreach (['examples/ledger/', 'examples/checkout/', 'examples/orders/'] as $prefix) {
        expect($releaseValidation)->toContain($prefix);
    }

    $workflow = (string) file_get_contents($root.'/.github/workflows/ci.yml');
    expect($workflow)->toContain('  examples:')
        ->toContain('php scripts/verify-examples.php --run --clean')
        ->toContain('--project=examples/ledger');

    $manual = (string) file_get_contents($root.'/docs/manual.md');
    expect($manual)->toContain('examples/ledger')
        ->toContain('scripts/verify-examples.php')
        ->toContain('examples/manual');
});

it('ships the documented example proof and mutation files', function (): void {
    $root = Tools::root();

    foreach ([
        'examples/ledger/lean/lean/Ledger.lean',
        'examples/ledger/histories/posting-lifecycle.json',
        'examples/ledger/phpstan.neon',
        'examples/ledger/phpstan-invalid.neon',
        'examples/ledger/fixtures/InvalidLedgerContract.php',
        'examples/ledger/checks.json',
        'examples/ledger/properties/transfer-balance.php',
        'examples/checkout/properties/split.php',
        'examples/checkout/witness.json',
        'examples/checkout/predicates/split.php',
        'examples/checkout/predicates/correct-split.php',
        'examples/orders/scenarios/order-lifecycle.json',
        'examples/orders/replay-orders.php',
    ] as $file) {
        expect(is_file($root.'/'.$file))->toBeTrue($file);
    }

    $witness = json_decode((string) file_get_contents($root.'/examples/checkout/witness.json'), true, 512, JSON_THROW_ON_ERROR);
    expect($witness['format'])->toBe('pest-formal-witness');
    expect($witness['assignments'])->toBe([
        ['name' => 'total', 'type' => 'integer', 'value' => '1'],
        ['name' => 'first', 'type' => 'integer', 'value' => '0'],
        ['name' => 'second', 'type' => 'integer', 'value' => '0'],
    ]);
});
