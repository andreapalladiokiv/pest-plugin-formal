#!/usr/bin/env php
<?php

declare(strict_types=1);

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

const EXAMPLES_PACKAGE = 'sanchous98/pest-plugin-formal';
const EXAMPLES_VERSION = '1.0.0';

$root = dirname(__DIR__);
$run = in_array('--run', $argv, true);
$clean = in_array('--clean', $argv, true);
$only = null;

foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--help' || $argument === '-h') {
        echo "Usage: php scripts/verify-examples.php [--run] [--clean] [--only=<name>]\n";
        echo "Repository-only validation for examples in a source checkout with development vendor.\n";
        echo "Without --run only metadata, files, locks and git hygiene are validated.\n";
        echo "--clean removes generated vendor/build/.lake/.formal-cache directories before --run.\n";
        exit(0);
    }

    if (str_starts_with($argument, '--only=')) {
        $only = substr($argument, strlen('--only='));
        continue;
    }

    if (! in_array($argument, ['--run', '--clean'], true)) {
        fwrite(STDERR, "Unknown argument: {$argument}\n");
        exit(2);
    }
}

$repositoryExampleDirectories = ['examples/refund', 'examples/ledger', 'examples/checkout', 'examples/orders'];
$hasRepositoryExamples = false;

foreach ($repositoryExampleDirectories as $repositoryExampleDirectory) {
    if (is_dir($root . '/' . $repositoryExampleDirectory)) {
        $hasRepositoryExamples = true;
        break;
    }
}

$hasDevelopmentVendor = is_file($root . '/vendor/autoload.php');
$hasGitMetadata = file_exists($root . '/.git');

if (! $hasRepositoryExamples && ! $hasDevelopmentVendor && ! $hasGitMetadata) {
    echo "verify-examples: repository-only validation skipped for installed distribution (repository examples and development vendor are absent).\n";
    exit(0);
}

if (! $hasDevelopmentVendor) {
    fwrite(STDERR, "Example validation failed: repository checkout is missing vendor/autoload.php; run composer install first.\n");
    exit(1);
}

require_once $root . '/vendor/autoload.php';

function examplesFail(string $message): never
{
    fwrite(STDERR, "Example validation failed: {$message}\n");
    exit(1);
}

function removeTree(string $directory): void
{
    if (! is_dir($directory)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($directory);
}

/**
 * @return list<string>
 */
function composerExecutable(string $path): array
{
    return str_ends_with(strtolower($path), '.phar') ? [PHP_BINARY, $path] : [$path];
}

/**
 * @return list<string>
 */
function composerCommand(): array
{
    $configured = getenv('FORMAL_COMPOSER');

    if (is_string($configured) && trim($configured) !== '') {
        return composerExecutable($configured);
    }

    $composerBinary = getenv('COMPOSER_BINARY');

    if (is_string($composerBinary) && trim($composerBinary) !== '') {
        return composerExecutable($composerBinary);
    }

    foreach (['composer', 'composer.phar'] as $candidate) {
        $found = new ExecutableFinder()->find($candidate);

        if ($found !== null) {
            return composerExecutable($found);
        }
    }

    examplesFail('Composer executable was not found. Set FORMAL_COMPOSER=/path/to/composer (or composer.phar), run via a Composer script so COMPOSER_BINARY is available, or add composer/composer.phar to PATH.');
}

/**
 * @param  array<string, string|false>  $overrides
 * @return array<string, string|false>
 */
function sanitizedEnvironment(array $overrides = []): array
{
    $allowed = [
        'PATH',
        'HOME',
        'TMPDIR',
        'TMP',
        'TEMP',
        'USER',
        'LOGNAME',
        'SHELL',
        'LANG',
        'LC_ALL',
        'LC_CTYPE',
        'TERM',
        'TZ',
        'XDG_CACHE_HOME',
        'XDG_CONFIG_HOME',
        'XDG_DATA_HOME',
    ];

    $environment = [];

    foreach ([getenv(), $_ENV, $_SERVER] as $source) {
        foreach (array_keys($source) as $key) {
            if (is_string($key) && $key !== '') {
                $environment[$key] = false;
            }
        }
    }

    foreach ($allowed as $key) {
        $value = getenv($key);

        if (is_string($value)) {
            $environment[$key] = $value;
            continue;
        }

        $serverValue = $_SERVER[$key] ?? null;

        if (is_string($serverValue)) {
            $environment[$key] = $serverValue;
        }
    }

    foreach ($overrides as $key => $value) {
        $environment[$key] = $value;
    }

    return $environment;
}

/**
 * @param  list<string>  $command
 * @param  array<string, string|false>|null  $environment
 */
function runCommand(array $command, string $cwd, int $timeout = 300, ?array $environment = null): Process
{
    $process = new Process($command, $cwd, sanitizedEnvironment($environment ?? []), null, $timeout);
    $process->run();

    return $process;
}

/**
 * @param  list<string>  $command
 * @param  array<string, string|false>|null  $environment
 */
function requireSuccess(array $command, string $cwd, int $timeout = 300, ?array $environment = null): string
{
    $process = runCommand($command, $cwd, $timeout, $environment);
    $output = $process->getOutput() . $process->getErrorOutput();

    if ($process->getExitCode() !== 0) {
        examplesFail('Command failed: ' . implode(' ', $command) . "\n" . $output);
    }

    return $output;
}

/**
 * @param  list<string>  $command
 * @param  array<string, string|false>|null  $environment
 */
function requireFailure(array $command, string $cwd, int $timeout = 300, ?array $environment = null): string
{
    $process = runCommand($command, $cwd, $timeout, $environment);
    $output = $process->getOutput() . $process->getErrorOutput();

    if ($process->getExitCode() === 0) {
        examplesFail('Command unexpectedly succeeded: ' . implode(' ', $command) . "\n" . $output);
    }

    if ($process->getExitCode() === 2) {
        examplesFail('Command failed with a usage error (exit 2): ' . implode(' ', $command) . "\n" . $output);
    }

    return $output;
}

/**
 * @param  list<string>  $needles
 */
function requireOutputContains(string $output, array $needles, string $label): void
{
    foreach ($needles as $needle) {
        if (! str_contains($output, $needle)) {
            examplesFail("Missing output for {$label}: expected to find {$needle}\n{$output}");
        }
    }
}

function exampleComposerContentHash(string $composerJson): string
{
    $content = json_decode($composerJson, true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($content)) {
        examplesFail('composer.json must contain a JSON object.');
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
 * @param  list<string>  $requiredFiles
 */
function validateExampleMetadata(string $root, string $name, array $requiredFiles, bool $requiresManifest = true, bool $requiresReadme = true): void
{
    $example = $root . '/examples/' . $name;

    if (! is_dir($example)) {
        examplesFail("Example directory is missing: examples/{$name}");
    }

    foreach ($requiredFiles as $relative) {
        if (! is_file($example . '/' . $relative)) {
            examplesFail("Example examples/{$name} is missing required file: {$relative}");
        }
    }

    if ($requiresManifest) {
        $composerFile = $example . '/composer.json';
        $composer = json_decode((string) file_get_contents($composerFile), true, 512, JSON_THROW_ON_ERROR);

        if (($composer['name'] ?? null) !== 'pest-formal/' . $name . '-example') {
            examplesFail("examples/{$name}/composer.json has an unexpected package name.");
        }

        if (($composer['require']['php'] ?? null) !== '^8.4') {
            examplesFail("examples/{$name}/composer.json must require php ^8.4.");
        }

        if (($composer['require']['pestphp/pest'] ?? null) !== '~5.4.0') {
            examplesFail("examples/{$name}/composer.json must require pestphp/pest ~5.4.0.");
        }

        if (($composer['require'][EXAMPLES_PACKAGE] ?? null) !== EXAMPLES_VERSION) {
            examplesFail("examples/{$name}/composer.json must require " . EXAMPLES_PACKAGE . ' ' . EXAMPLES_VERSION . '.');
        }

        $pathRepositoryFound = false;

        foreach ($composer['repositories'] ?? [] as $repository) {
            if (($repository['type'] ?? null) !== 'path') {
                continue;
            }

            $url = (string) ($repository['url'] ?? '');
            $resolved = realpath($example . '/' . $url);
            $versions = $repository['options']['versions'] ?? [];

            if ($resolved !== realpath($root)
                || ($versions[EXAMPLES_PACKAGE] ?? null) !== EXAMPLES_VERSION
                || ($repository['options']['symlink'] ?? false) !== true) {
                examplesFail("examples/{$name} must use a path repository to the package root with version " . (EXAMPLES_VERSION) . " and symlink true.");
            }

            $pathRepositoryFound = true;
        }

        if (! $pathRepositoryFound) {
            examplesFail("examples/{$name}/composer.json is missing the package path repository.");
        }

        $lockFile = $example . '/composer.lock';

        if (! is_file($lockFile)) {
            examplesFail("examples/{$name}/composer.lock is missing.");
        }

        $lock = json_decode((string) file_get_contents($lockFile), true, 512, JSON_THROW_ON_ERROR);
        $lockedPlugin = null;

        foreach ([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])] as $package) {
            if (is_array($package) && ($package['name'] ?? null) === EXAMPLES_PACKAGE) {
                $lockedPlugin = $package;
            }
        }

        if (! is_array($lockedPlugin) || ($lockedPlugin['version'] ?? null) !== EXAMPLES_VERSION) {
            examplesFail("examples/{$name}/composer.lock must lock " . EXAMPLES_PACKAGE . ' ' . EXAMPLES_VERSION . '.');
        }

        $expectedContentHash = exampleComposerContentHash((string) file_get_contents($composerFile));

        if (($lock['content-hash'] ?? null) !== $expectedContentHash) {
            examplesFail("examples/{$name}/composer.lock content-hash is stale; expected {$expectedContentHash}.");
        }

        $dist = $lockedPlugin['dist'] ?? null;
        $transportOptions = $lockedPlugin['transport-options'] ?? null;
        $reference = is_array($dist) ? ($dist['reference'] ?? null) : null;

        if (! is_array($dist)
            || ($dist['type'] ?? null) !== 'path'
            || ($dist['url'] ?? null) !== '../..'
            || ! is_string($reference)
            || preg_match('/^[0-9a-f]{40}$/', $reference) !== 1
            || ! is_array($transportOptions)
            || ($transportOptions['symlink'] ?? null) !== true) {
            examplesFail("examples/{$name}/composer.lock must lock a path dist package at ../.. with symlink true and a 40-hex reference.");
        }
    }

    if ($requiresReadme) {
        $readme = (string) file_get_contents($example . '/README.md');
        requireOutputContains($readme, ['composer install', 'vendor/bin/pest'], "examples/{$name}/README.md");
    }

    $testFiles = glob($example . '/tests/*Test.php');

    if ($testFiles === false) {
        $testFiles = [];
    }

    if ($testFiles === []) {
        examplesFail("examples/{$name} has no tests/*Test.php files.");
    }

    try {
        $git = runCommand(['git', 'ls-files', '--', 'examples/' . $name], $root, 30);
    } catch (Throwable $exception) {
        examplesFail("Unable to run git ls-files for examples/{$name}: {$exception->getMessage()}");
    }

    if ($git->getExitCode() !== 0) {
        $gitOutput = trim($git->getOutput() . $git->getErrorOutput());
        examplesFail("Unable to verify tracked artifacts for examples/{$name} with git ls-files (exit {$git->getExitCode()}): {$gitOutput}");
    }

    $trackedLines = preg_split('/\R/', trim($git->getOutput()));

    if ($trackedLines === false) {
        $trackedLines = [];
    }

    foreach ($trackedLines as $tracked) {
        if ($tracked === '') {
            continue;
        }

        if (preg_match('#(^|/)(vendor|build|\.lake|\.formal-cache|\.phpunit\.cache)(/|$)#', $tracked) === 1
            || str_ends_with($tracked, '.result.cache')
            || str_ends_with($tracked, '/lake-manifest.json')) {
            examplesFail("Generated artifact is tracked in git: {$tracked}");
        }
    }
}

function cleanExample(string $example): void
{
    foreach (['vendor', 'build', '.lake', '.formal-cache', '.phpunit.cache', '.phpunit.result.cache', 'lean/.lake', 'lean/lake-manifest.json'] as $relative) {
        $path = $example . '/' . $relative;

        if (is_dir($path) && ! is_link($path)) {
            removeTree($path);
        } elseif (is_file($path) || is_link($path)) {
            unlink($path);
        }
    }
}

function installExample(string $example, string $name, bool $clean): void
{
    if ($clean) {
        cleanExample($example);
    }

    requireSuccess([
        ...composerCommand(),
        'install',
        '--no-interaction',
        '--no-progress',
        '--prefer-dist',
    ], $example, 300);

    if (! is_file($example . '/vendor/bin/pest')
        || ! is_file($example . '/vendor/bin/pest-formal')
        || ! is_file($example . '/vendor/pest-plugins.json')) {
        examplesFail("Composer install did not register Pest Formal for examples/{$name}.");
    }

    $plugins = json_decode((string) file_get_contents($example . '/vendor/pest-plugins.json'), true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($plugins) || ! in_array(\Pest\Formal\Plugin::class, $plugins, true)) {
        examplesFail("Pest Formal plugin was not registered for examples/{$name}.");
    }
}

/**
 * @param  list<string>  $arguments
 * @return list<string>
 */
function pestCommand(string $example, array $arguments = []): array
{
    return [PHP_BINARY, $example . '/vendor/bin/pest', '--colors=never', ...$arguments];
}

function runExample(string $name, string $example, bool $clean): void
{
    installExample($example, $name, $clean);

    requireSuccess(pestCommand($example), $example, 300);
    echo "PASS examples/{$name}: pest\n";

    switch ($name) {
        case 'refund':
            requireSuccess([
                PHP_BINARY,
                $example . '/replay-history.php',
                '--history=histories/duplicate-failing.json',
                '--variant=correct',
            ], $example, 120);
            foreach (['duplicate-id', 'counter', 'snapshot'] as $variant) {
                $output = requireFailure([
                    PHP_BINARY,
                    $example . '/replay-history.php',
                    '--history=histories/duplicate-failing.json',
                    '--variant=' . $variant,
                ], $example, 120);
                requireOutputContains($output, ['Divergence reproduced'], "examples/refund {$variant}");
            }
            echo "PASS examples/refund: replay variants\n";
            return;

        case 'ledger':
            $filtered = requireSuccess(
                pestCommand($example, ['--filter=Ledger.replaySplit_eq_full']),
                $example,
                240,
            );
            requireOutputContains($filtered, ['Lean proof Ledger.replaySplit_eq_full'], 'examples/ledger filtered');
            $parallel = requireSuccess(pestCommand($example, ['--parallel']), $example, 300);
            requireOutputContains($parallel, ['Tests:'], 'examples/ledger parallel');
            echo "PASS examples/ledger: filtered and parallel pest\n";

            requireSuccess([
                PHP_BINARY,
                $example . '/vendor/bin/phpstan',
                'analyse',
                '-c',
                'phpstan.neon',
                '--no-progress',
            ], $example, 180);
            $invalid = requireFailure([
                PHP_BINARY,
                $example . '/vendor/bin/phpstan',
                'analyse',
                '-c',
                'phpstan-invalid.neon',
                '--no-progress',
                '--error-format=json',
            ], $example, 180);
            requireOutputContains($invalid, ['Currency::JPY', 'Unknown field minorUnit', 'incompatible operand types'], 'examples/ledger invalid PHPStan');
            echo "PASS examples/ledger: phpstan pass and fail fixture\n";

            $report = requireSuccess([
                PHP_BINARY,
                $example . '/vendor/bin/pest-formal',
                'verify',
                '--manifest=checks.json',
                '--json',
                '--cache-dir=' . $example . '/build/verification-cache',
            ], $example, 180);
            $decoded = json_decode($report, true, 512, JSON_THROW_ON_ERROR);

            if (($decoded['schema'] ?? null) !== 'pest-formal-report'
                || ($decoded['status'] ?? null) !== 'passed'
                || ($decoded['summary']['total'] ?? null) !== 3) {
                examplesFail("examples/ledger report CLI output is unexpected:\n{$report}");
            }
            echo "PASS examples/ledger: CLI report\n";

            $correct = requireSuccess([
                PHP_BINARY,
                $example . '/replay-ledger.php',
                '--history=histories/posting-lifecycle.json',
                '--variant=correct',
            ], $example, 60);
            requireOutputContains($correct, ['No divergence'], 'examples/ledger correct replay');
            $duplicate = requireFailure([
                PHP_BINARY,
                $example . '/replay-ledger.php',
                '--history=histories/posting-lifecycle.json',
                '--variant=duplicate',
            ], $example, 60);
            requireOutputContains($duplicate, ['Divergence reproduced', 'observed status=posted'], 'examples/ledger duplicate replay');
            echo "PASS examples/ledger: replay and mutation\n";
            return;

        case 'checkout':
            $filtered = requireSuccess(
                pestCommand($example, ['--filter=Counterexample split rounding witness']),
                $example,
                240,
            );
            requireOutputContains($filtered, ['Counterexample split rounding witness', 'Status: refuted'], 'examples/checkout filtered');
            $parallel = requireSuccess(pestCommand($example, ['--parallel']), $example, 300);
            requireOutputContains($parallel, ['Tests:'], 'examples/checkout parallel');
            echo "PASS examples/checkout: filtered and parallel pest\n";

            $replay = requireSuccess([
                PHP_BINARY,
                $example . '/vendor/bin/pest-formal',
                'replay',
                '--spec=properties/split.php',
                '--witness=witness.json',
                '--php=predicates/split.php',
                '--budget=200',
            ], $example, 120);
            requireOutputContains($replay, ['Status: refuted', 'Minimized: {"total":1,"first":0,"second":0}', 'Replay classification: model_violation'], 'examples/checkout replay CLI');
            echo "PASS examples/checkout: replay CLI\n";
            return;

        case 'orders':
            $filtered = requireSuccess(
                pestCommand($example, ['--filter=Lean proof an order follows only the allowed status transitions']),
                $example,
                240,
            );
            requireOutputContains($filtered, ['Lean proof an order follows only the allowed status transitions'], 'examples/orders filtered');
            $parallel = requireSuccess(pestCommand($example, ['--parallel']), $example, 300);
            requireOutputContains($parallel, ['Tests:'], 'examples/orders parallel');
            echo "PASS examples/orders: filtered and parallel pest\n";

            $correct = requireSuccess([
                PHP_BINARY,
                $example . '/replay-orders.php',
                '--fixture=scenarios/order-lifecycle.json',
                '--variant=correct',
            ], $example, 60);
            requireOutputContains($correct, ['No divergence', 'Order conformance: 4/4 scenarios, 19/19 steps passed'], 'examples/orders correct replay');
            $mutated = requireFailure([
                PHP_BINARY,
                $example . '/replay-orders.php',
                '--fixture=scenarios/order-lifecycle.json',
                '--variant=terminal-mutation',
            ], $example, 60);
            requireOutputContains($mutated, ['Divergence reproduced', 'Expected: event=order.rejected', 'Observed: event=order.paid'], 'examples/orders terminal mutation replay');
            echo "PASS examples/orders: scenario conformance and mutation\n";
            return;

        default:
            examplesFail("Example examples/{$name} reached --run without an explicit handler.");
    }
}

$examples = [
    'manual' => [
        'required' => [
            'tests/ManualTest.php',
            'src/ManualRefundService.php',
            'src/ManualRefundImplementation.php',
            'lean/lean/Manual.lean',
            'counterexample/property.php',
            'scenarios/refund.json',
        ],
        'manifest' => false,
        'readme' => false,
    ],
    'refund' => [
        'required' => ['composer.json', 'composer.lock', 'README.md', 'replay-history.php', 'histories/duplicate-failing.json'],
        'manifest' => true,
    ],
    'ledger' => [
        'required' => [
            'composer.json',
            'composer.lock',
            'README.md',
            'checks.json',
            'phpstan.neon',
            'phpstan-invalid.neon',
            'histories/posting-lifecycle.json',
            'lean/lean/Ledger.lean',
        ],
        'manifest' => true,
    ],
    'checkout' => [
        'required' => [
            'composer.json',
            'composer.lock',
            'README.md',
            'witness.json',
            'properties/split.php',
            'predicates/split.php',
        ],
        'manifest' => true,
    ],
    'orders' => [
        'required' => [
            'composer.json',
            'composer.lock',
            'README.md',
            'scenarios/order-lifecycle.json',
            'replay-orders.php',
        ],
        'manifest' => true,
    ],
];

if ($only !== null && ! isset($examples[$only])) {
    examplesFail("Unknown example for --only: {$only}");
}

foreach ($examples as $name => $definition) {
    if ($only !== null && $only !== $name) {
        continue;
    }

    validateExampleMetadata($root, $name, $definition['required'], $definition['manifest'], $definition['readme'] ?? true);
    echo "Examples metadata OK: examples/{$name}\n";
}

if (! $run) {
    echo "Example metadata validation passed.\n";
    exit(0);
}

foreach (array_keys($examples) as $name) {
    if ($only !== null && $only !== $name) {
        continue;
    }

    if ($name === 'manual') {
        // The shipped manual is validated from clean path and dist installs by
        // fixtures/manual/validate.php (composer validate:manual) in CI.
        echo "Skipping manual --run: covered by composer validate:manual.\n";
        continue;
    }

    runExample($name, $root . '/examples/' . $name, $clean);
}

echo "All selected examples passed.\n";
exit(0);
