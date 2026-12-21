<?php

declare(strict_types=1);

use Pest\Formal\Tests\Support\Tools;

/**
 * @param  mixed  $value
 */
function examplesCanonicalizeLockMetadata(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    if (! array_is_list($value)) {
        ksort($value);
    }

    foreach ($value as $key => $item) {
        $value[$key] = examplesCanonicalizeLockMetadata($item);
    }

    return $value;
}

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

    foreach (['refund', 'ledger', 'checkout', 'orders'] as $name) {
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
        expect($lockedPlugin['dist']['type'] ?? null)->toBe('path', $name);
        expect($lockedPlugin['dist']['url'] ?? null)->toBe('../..', $name);
        expect($lockedPlugin['transport-options']['symlink'] ?? null)->toBeTrue($name);

        $reference = (string) ($lockedPlugin['dist']['reference'] ?? '');
        expect($reference)->toMatch('/^[0-9a-f]{40}$/', $name);
        $commit = Tools::run(['git', 'cat-file', '-e', $reference.'^{commit}'], $root, 30);
        expect($commit->getExitCode())->toBe(0, "{$name} lock reference is not a commit: {$reference}");
        $ancestor = Tools::run(['git', 'merge-base', '--is-ancestor', $reference, 'HEAD'], $root, 30);
        expect($ancestor->getExitCode())->toBe(0, "{$name} lock reference is not an ancestor of HEAD: {$reference}");

        $rootComposer = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $rootComposer['license'] = (array) $rootComposer['license'];
        foreach ($rootComposer['scripts'] ?? [] as $scriptName => $script) {
            if (is_string($script)) {
                $rootComposer['scripts'][$scriptName] = [$script];
            }
        }
        foreach ([
            'name',
            'description',
            'type',
            'license',
            'homepage',
            'support',
            'archive',
            'scripts',
            'require',
            'require-dev',
            'autoload',
            'autoload-dev',
            'extra',
            'bin',
        ] as $field) {
            expect(examplesCanonicalizeLockMetadata($lockedPlugin[$field] ?? null))
                ->toBe(examplesCanonicalizeLockMetadata($rootComposer[$field] ?? null), "{$name} lock {$field} metadata is stale");
        }

        $lockedKeywords = (array) ($lockedPlugin['keywords'] ?? []);
        $rootKeywords = (array) ($rootComposer['keywords'] ?? []);
        sort($lockedKeywords);
        sort($rootKeywords);
        expect($lockedKeywords)->toBe($rootKeywords, "{$name} lock keywords metadata is stale");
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

it('keeps standalone example replay scripts from falling back to the repository autoloader', function (): void {
    $root = Tools::root();

    foreach ([
        'refund' => ['replay-history.php', 'src', 'histories'],
        'ledger' => ['replay-ledger.php', 'src', 'histories'],
        'orders' => ['replay-orders.php', 'src', 'scenarios'],
    ] as $name => $entries) {
        $copy = $root.'/build/root-fallback-'.$name;
        Tools::removeDirectory($copy);
        Tools::ensureDirectory($copy);

        foreach ($entries as $entry) {
            $source = $root.'/examples/'.$name.'/'.$entry;
            $target = $copy.'/'.$entry;

            if (is_dir($source)) {
                Tools::copyDirectory($source, $target);
            } else {
                copy($source, $target);
            }
        }

        $script = $copy.'/'.$entries[0];
        $arguments = $name === 'orders'
            ? ['--fixture=scenarios/order-lifecycle.json', '--variant=correct']
            : ($name === 'ledger'
                ? ['--history=histories/posting-lifecycle.json', '--variant=correct']
                : ['--history=histories/duplicate-failing.json', '--variant=correct']);

        $process = Tools::run([PHP_BINARY, $script, ...$arguments], $copy, 60);
        $output = $process->getOutput().$process->getErrorOutput();

        expect($process->getExitCode())->toBe(2, "{$name}: {$output}");
        expect($output)->toContain('Unable to locate Composer autoloader. Run composer install first.');
        Tools::removeDirectory($copy);
    }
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
