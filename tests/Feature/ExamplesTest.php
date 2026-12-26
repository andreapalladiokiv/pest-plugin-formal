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

function examplesComposerContentHash(string $composerJson): string
{
    $content = json_decode($composerJson, true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($content)) {
        return 'invalid-composer-json';
    }

    $relevant = [];

    foreach ([
        'name',
        'version',
        'require',
        'require-dev',
        'conflict',
        'replace',
        'provide',
        'minimum-stability',
        'prefer-stable',
        'repositories',
        'extra',
    ] as $key) {
        if (array_key_exists($key, $content)) {
            $relevant[$key] = $content[$key];
        }
    }

    if (is_array($content['config'] ?? null)) {
        foreach (['platform', 'policy'] as $key) {
            if (array_key_exists($key, $content['config'])) {
                $relevant['config'][$key] = $content['config'][$key];
            }
        }
    }

    ksort($relevant);

    return hash('md5', json_encode($relevant, JSON_THROW_ON_ERROR));
}

/**
 * @return list<string>
 */
function examplesLockValidationErrors(string $root, string $name): array
{
    $example = $root . '/examples/' . $name;
    $composerFile = $example . '/composer.json';
    $lockFile = $example . '/composer.lock';

    if (! is_file($composerFile) || ! is_file($lockFile)) {
        return ["{$name} is missing composer.json or composer.lock"];
    }

    $errors = [];
    $composerContents = (string) file_get_contents($composerFile);
    $lock = json_decode((string) file_get_contents($lockFile), true, 512, JSON_THROW_ON_ERROR);

    if (($lock['content-hash'] ?? null) !== examplesComposerContentHash($composerContents)) {
        $errors[] = "{$name} lock content-hash is stale";
    }

    $lockedPlugin = null;

    foreach ([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])] as $package) {
        if (is_array($package) && ($package['name'] ?? null) === 'sanchous98/pest-plugin-formal') {
            $lockedPlugin = $package;
        }
    }

    if (! is_array($lockedPlugin)) {
        return [...$errors, "{$name} lock is missing sanchous98/pest-plugin-formal"];
    }

    if (($lockedPlugin['version'] ?? null) !== '1.0.0') {
        $errors[] = "{$name} lock plugin version is not 1.0.0";
    }

    if (($lockedPlugin['dist']['type'] ?? null) !== 'path') {
        $errors[] = "{$name} lock plugin dist type is not path";
    }

    if (($lockedPlugin['dist']['url'] ?? null) !== '../..') {
        $errors[] = "{$name} lock plugin dist url is not ../..";
    }

    if (($lockedPlugin['transport-options']['symlink'] ?? null) !== true) {
        $errors[] = "{$name} lock plugin transport-options symlink is not true";
    }

    $reference = (string) ($lockedPlugin['dist']['reference'] ?? '');

    if (preg_match('/^[0-9a-f]{40}$/', $reference) !== 1) {
        $errors[] = "{$name} lock plugin dist reference is not a 40-hex hash: {$reference}";
    }

    $rootComposer = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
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
        if (examplesCanonicalizeLockMetadata($lockedPlugin[$field] ?? null)
            !== examplesCanonicalizeLockMetadata($rootComposer[$field] ?? null)) {
            $errors[] = "{$name} lock {$field} metadata is stale";
        }
    }

    $lockedKeywords = (array) ($lockedPlugin['keywords'] ?? []);
    $rootKeywords = (array) ($rootComposer['keywords'] ?? []);
    sort($lockedKeywords);
    sort($rootKeywords);

    if ($lockedKeywords !== $rootKeywords) {
        $errors[] = "{$name} lock keywords metadata is stale";
    }

    return $errors;
}

it('validates example metadata, locks, documentation index and CI wiring', function (): void {
    $root = Tools::root();
    $process = Tools::run([
        PHP_BINARY,
        $root . '/scripts/verify-examples.php',
    ], $root, 60);
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);
    foreach (['manual', 'refund', 'ledger', 'checkout', 'orders'] as $name) {
        expect($output)->toContain("Examples metadata OK: examples/{$name}");
    }
    expect($output)->toContain('Example metadata validation passed.');

    $readme = (string) file_get_contents($root . '/README.md');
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
        $example = $root . '/examples/' . $name;
        expect(is_file($example . '/composer.json'))->toBeTrue($name);
        expect(is_file($example . '/composer.lock'))->toBeTrue($name);
        expect(is_file($example . '/README.md'))->toBeTrue($name);
        expect(glob($example . '/tests/*Test.php') ?: [])->not->toBeEmpty($name);

        $composer = json_decode((string) file_get_contents($example . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        expect($composer['require']['sanchous98/pest-plugin-formal'])->toBe('1.0.0', $name);
        expect($composer['require']['pestphp/pest'])->toBe('~5.4.0', $name);

        expect(examplesLockValidationErrors($root, $name))->toBe([], $name);
    }

    $composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    foreach (['/examples/ledger', '/examples/checkout', '/examples/orders'] as $excluded) {
        expect($composer['archive']['exclude'] ?? [])->toContain($excluded);
    }
    expect($composer['scripts']['validate:examples'] ?? '')->toContain('scripts/verify-examples.php --run --clean');

    $attributes = (string) file_get_contents($root . '/.gitattributes');
    foreach (['/examples/ledger export-ignore', '/examples/checkout export-ignore', '/examples/orders export-ignore'] as $line) {
        expect($attributes)->toContain($line);
    }

    $releaseValidation = (string) file_get_contents($root . '/fixtures/release-1.0/validate.php');
    foreach (['examples/ledger/', 'examples/checkout/', 'examples/orders/'] as $prefix) {
        expect($releaseValidation)->toContain($prefix);
    }

    $workflow = (string) file_get_contents($root . '/.github/workflows/ci.yml');
    expect($workflow)->toContain('  examples:')
        ->toContain('php scripts/verify-examples.php --run --clean')
        ->toContain('--project=examples/ledger');

    $manual = (string) file_get_contents($root . '/docs/manual.md');
    expect($manual)->toContain('examples/ledger')
        ->toContain('scripts/verify-examples.php')
        ->toContain('examples/manual')
        ->toContain('repository-only');

    $script = (string) file_get_contents($root . '/scripts/verify-examples.php');
    expect($script)
        ->toContain("getenv('FORMAL_COMPOSER')")
        ->toContain("getenv('COMPOSER_BINARY')")
        ->toContain('function sanitizedEnvironment')
        ->toContain("case 'orders':")
        ->toContain('reached --run without an explicit handler')
        ->toContain('repository-only validation skipped for installed distribution')
        ->toContain('exampleComposerContentHash');
});

it('validates lock metadata without the referenced commit in a squashed history', function (): void {
    $root = Tools::root();
    $fixture = Tools::buildDirectory('examples-squash-lock');
    Tools::ensureDirectory($fixture . '/examples/refund');
    copy($root . '/composer.json', $fixture . '/composer.json');
    copy($root . '/examples/refund/composer.json', $fixture . '/examples/refund/composer.json');

    $lock = json_decode((string) file_get_contents($root . '/examples/refund/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    $reference = null;

    foreach ([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])] as $package) {
        if (is_array($package) && ($package['name'] ?? null) === 'sanchous98/pest-plugin-formal') {
            $reference = $package['dist']['reference'] ?? null;
        }
    }

    expect($reference)->toBeString();
    expect($reference)->toMatch('/^[0-9a-f]{40}$/');

    file_put_contents($fixture . '/examples/refund/composer.lock', json_encode($lock, JSON_THROW_ON_ERROR));

    foreach ([
        ['git', 'init', '-q'],
        ['git', 'add', '.'],
        ['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '-q', '-m', 'squash merge without referenced commit'],
    ] as $command) {
        $git = Tools::run($command, $fixture, 30);
        expect($git->getExitCode())->toBe(0, $git->getOutput() . $git->getErrorOutput());
    }

    $missing = Tools::run(['git', 'cat-file', '-e', (string) $reference . '^{commit}'], $fixture, 30);
    expect($missing->getExitCode())->not->toBe(0);

    expect(examplesLockValidationErrors($fixture, 'refund'))->toBe([]);

    $stale = $lock;
    $stale['content-hash'] = str_repeat('0', 32);
    file_put_contents($fixture . '/examples/refund/composer.lock', json_encode($stale, JSON_THROW_ON_ERROR));
    expect(examplesLockValidationErrors($fixture, 'refund'))->not->toBe([]);
});

it('keeps standalone example replay scripts from falling back to the repository autoloader', function (): void {
    $root = Tools::root();

    foreach ([
        'refund' => ['replay-history.php', 'src', 'histories'],
        'ledger' => ['replay-ledger.php', 'src', 'histories'],
        'orders' => ['replay-orders.php', 'src', 'scenarios'],
    ] as $name => $entries) {
        $copy = $root . '/build/root-fallback-' . $name;
        Tools::removeDirectory($copy);
        Tools::ensureDirectory($copy);

        foreach ($entries as $entry) {
            $source = $root . '/examples/' . $name . '/' . $entry;
            $target = $copy . '/' . $entry;

            if (is_dir($source)) {
                Tools::copyDirectory($source, $target);
            } else {
                copy($source, $target);
            }
        }

        $script = $copy . '/' . $entries[0];
        $arguments = $name === 'orders'
            ? ['--fixture=scenarios/order-lifecycle.json', '--variant=correct']
            : ($name === 'ledger'
                ? ['--history=histories/posting-lifecycle.json', '--variant=correct']
                : ['--history=histories/duplicate-failing.json', '--variant=correct']);

        $process = Tools::run([PHP_BINARY, $script, ...$arguments], $copy, 60);
        $output = $process->getOutput() . $process->getErrorOutput();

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
        expect(is_file($root . '/' . $file))->toBeTrue($file);
    }

    $witness = json_decode((string) file_get_contents($root . '/examples/checkout/witness.json'), true, 512, JSON_THROW_ON_ERROR);
    expect($witness['format'])->toBe('pest-formal-witness');
    expect($witness['assignments'])->toBe([
        ['name' => 'total', 'type' => 'integer', 'value' => '1'],
        ['name' => 'first', 'type' => 'integer', 'value' => '0'],
        ['name' => 'second', 'type' => 'integer', 'value' => '0'],
    ]);
});

it('skips repository-only example validation cleanly in an installed distribution layout', function (): void {
    $fixture = Tools::buildDirectory('examples-dist-layout');
    Tools::ensureDirectory($fixture . '/scripts');
    copy(Tools::root() . '/scripts/verify-examples.php', $fixture . '/scripts/verify-examples.php');

    $process = Tools::run([
        PHP_BINARY,
        $fixture . '/scripts/verify-examples.php',
        '--run',
        '--clean',
    ], $fixture, 60);
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);
    expect($output)->toContain('repository-only validation skipped for installed distribution');
});

it('fails explicitly when git ls-files cannot verify tracked example artifacts', function (): void {
    $root = Tools::root();
    $bin = Tools::buildDirectory('examples-fake-git');
    file_put_contents($bin . '/git', "#!/bin/sh\necho 'fatal: not a git repository' >&2\nexit 128\n");
    chmod($bin . '/git', 0o755);

    $process = Tools::run([
        PHP_BINARY,
        $root . '/scripts/verify-examples.php',
        '--only=manual',
    ], $root, 60, ['PATH' => $bin]);

    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(1, $output);
    expect($output)->toContain('Unable to verify tracked artifacts for examples/manual with git ls-files (exit 128)')
        ->toContain('fatal: not a git repository');
});

it('resolves Composer via COMPOSER_BINARY and sanitizes child environments for examples', function (): void {
    $root = Tools::root();
    $fixture = Tools::buildDirectory('examples-env-fixture');
    $example = $fixture . '/examples/refund';
    Tools::ensureDirectory($example . '/tests');
    Tools::ensureDirectory($example . '/histories');
    Tools::ensureDirectory($example . '/vendor/bin');
    Tools::ensureDirectory($fixture . '/fake-bin');
    Tools::ensureDirectory($fixture . '/tmp');
    Tools::ensureDirectory($fixture . '/scripts');

    symlink($root . '/vendor', $fixture . '/vendor');
    copy($root . '/scripts/verify-examples.php', $fixture . '/scripts/verify-examples.php');

    $composerJson = [
        'name' => 'pest-formal/refund-example',
        'require' => [
            'php' => '^8.4',
            'pestphp/pest' => '~5.4.0',
            'sanchous98/pest-plugin-formal' => '1.0.0',
        ],
        'repositories' => [[
            'type' => 'path',
            'url' => '../../',
            'options' => [
                'symlink' => true,
                'versions' => ['sanchous98/pest-plugin-formal' => '1.0.0'],
            ],
        ]],
    ];
    $composerJsonContents = json_encode($composerJson, JSON_THROW_ON_ERROR);
    file_put_contents($example . '/composer.json', $composerJsonContents);
    file_put_contents($example . '/composer.lock', json_encode([
        'content-hash' => examplesComposerContentHash($composerJsonContents),
        'packages' => [[
            'name' => 'sanchous98/pest-plugin-formal',
            'version' => '1.0.0',
            'dist' => [
                'type' => 'path',
                'url' => '../..',
                'reference' => str_repeat('a', 40),
            ],
            'transport-options' => ['symlink' => true],
        ]],
        'packages-dev' => [],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($example . '/README.md', "Run composer install then vendor/bin/pest.\n");
    file_put_contents($example . '/tests/RefundTest.php', "<?php\n");
    file_put_contents($example . '/histories/duplicate-failing.json', "{}\n");
    file_put_contents($example . '/replay-history.php', <<<'PHP'
<?php

declare(strict_types=1);

$variant = '';

foreach ($argv as $argument) {
    if (str_starts_with($argument, '--variant=')) {
        $variant = substr($argument, strlen('--variant='));
    }
}

if ($variant === 'correct') {
    echo "No divergence\n";
    exit(0);
}

echo "Divergence reproduced\n";
exit(1);

PHP);
    file_put_contents($example . '/vendor/bin/pest', "<?php echo \"Tests: 1 passed\\n\";\n");
    file_put_contents($example . '/vendor/bin/pest-formal', "<?php exit(0);\n");
    file_put_contents($example . '/vendor/pest-plugins.json', json_encode([\Pest\Formal\Plugin::class], JSON_THROW_ON_ERROR));

    file_put_contents($fixture . '/fake-bin/git', "#!/bin/sh\nexit 0\n");
    chmod($fixture . '/fake-bin/git', 0o755);

    $observedEnvironment = $fixture . '/observed-environment.json';
    $fakeComposer = $fixture . '/fake-composer.php';
    file_put_contents($fakeComposer, '#!' . PHP_BINARY . "\n<?php\nfile_put_contents(" . var_export($observedEnvironment, true) . ", json_encode(getenv(), JSON_THROW_ON_ERROR));\n");
    chmod($fakeComposer, 0o755);

    $testPath = $fixture . '/fake-bin:' . (getenv('PATH') ?: '/usr/bin:/bin');
    $testHome = $fixture . '/home';
    Tools::ensureDirectory($testHome);

    $process = Tools::run([
        PHP_BINARY,
        $fixture . '/scripts/verify-examples.php',
        '--run',
        '--only=refund',
    ], $fixture, 60, [
        'COMPOSER_BINARY' => $fakeComposer,
        'FORMAL_COMPOSER' => false,
        'PEST_FORMAL_CACHE_DIR' => '/stale/example-cache',
        'PEST_FORMAL_DISABLE_CACHE' => '1',
        'FORMAL_Z3_BINARY' => '/nonexistent/z3',
        'COMPOSER_HOME' => '/stale/composer-home',
        'PATH' => $testPath,
        'HOME' => $testHome,
        'TMPDIR' => $fixture . '/tmp',
    ]);

    $output = $process->getOutput() . $process->getErrorOutput();
    expect($process->getExitCode())->toBe(0, $output);
    expect($output)->toContain('PASS examples/refund: replay variants')
        ->toContain('All selected examples passed.');

    $observed = json_decode((string) file_get_contents($observedEnvironment), true, 512, JSON_THROW_ON_ERROR);
    expect($observed)->toBeArray()
        ->toHaveKey('PATH', $testPath)
        ->toHaveKey('HOME', $testHome)
        ->toHaveKey('TMPDIR', $fixture . '/tmp')
        ->not->toHaveKey('FORMAL_COMPOSER')
        ->not->toHaveKey('COMPOSER_BINARY')
        ->not->toHaveKey('COMPOSER_HOME')
        ->not->toHaveKey('FORMAL_Z3_BINARY')
        ->not->toHaveKey('PEST_FORMAL_CACHE_DIR')
        ->not->toHaveKey('PEST_FORMAL_DISABLE_CACHE');
});

it('fails clearly when no Composer executable can be resolved', function (): void {
    $root = Tools::root();
    $fixture = Tools::buildDirectory('examples-no-composer');
    $example = $fixture . '/examples/refund';
    Tools::ensureDirectory($example . '/tests');
    Tools::ensureDirectory($example . '/histories');
    Tools::ensureDirectory($fixture . '/fake-bin');
    Tools::ensureDirectory($fixture . '/scripts');
    symlink($root . '/vendor', $fixture . '/vendor');
    copy($root . '/scripts/verify-examples.php', $fixture . '/scripts/verify-examples.php');

    $composerJsonContents = json_encode([
        'name' => 'pest-formal/refund-example',
        'require' => [
            'php' => '^8.4',
            'pestphp/pest' => '~5.4.0',
            'sanchous98/pest-plugin-formal' => '1.0.0',
        ],
        'repositories' => [[
            'type' => 'path',
            'url' => '../../',
            'options' => [
                'symlink' => true,
                'versions' => ['sanchous98/pest-plugin-formal' => '1.0.0'],
            ],
        ]],
    ], JSON_THROW_ON_ERROR);
    file_put_contents($example . '/composer.json', $composerJsonContents);
    file_put_contents($example . '/composer.lock', json_encode([
        'content-hash' => examplesComposerContentHash($composerJsonContents),
        'packages' => [[
            'name' => 'sanchous98/pest-plugin-formal',
            'version' => '1.0.0',
            'dist' => [
                'type' => 'path',
                'url' => '../..',
                'reference' => str_repeat('b', 40),
            ],
            'transport-options' => ['symlink' => true],
        ]],
        'packages-dev' => [],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($example . '/README.md', "composer install\nvendor/bin/pest\n");
    file_put_contents($example . '/tests/RefundTest.php', "<?php\n");
    file_put_contents($example . '/histories/duplicate-failing.json', "{}\n");
    file_put_contents($example . '/replay-history.php', "<?php\n");
    file_put_contents($fixture . '/fake-bin/git', "#!/bin/sh\nexit 0\n");
    chmod($fixture . '/fake-bin/git', 0o755);

    $process = Tools::run([
        PHP_BINARY,
        $fixture . '/scripts/verify-examples.php',
        '--run',
        '--only=refund',
    ], $fixture, 60, [
        'PATH' => $fixture . '/fake-bin',
        'FORMAL_COMPOSER' => false,
        'COMPOSER_BINARY' => false,
    ]);

    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(1, $output);
    expect($output)->toContain('Example validation failed: Composer executable was not found.')
        ->toContain('FORMAL_COMPOSER');
});
