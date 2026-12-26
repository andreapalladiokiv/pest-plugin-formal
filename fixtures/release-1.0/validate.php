#!/usr/bin/env php
<?php

declare(strict_types=1);

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

const RELEASE_VERSION = '1.0.0';
const RELEASE_PACKAGE = 'sanchous98/pest-plugin-formal';
const MAX_ARCHIVE_BYTES = 5 * 1024 * 1024;

$root = dirname(__DIR__, 2);
$workDirectory = $root . '/build/release-1.0';

foreach ($argv as $argument) {
    if (str_starts_with($argument, '--work-dir=')) {
        $workDirectory = substr($argument, strlen('--work-dir='));
    }
}

function releaseFail(string $message): never
{
    fwrite(STDERR, "Release validation failed: {$message}\n");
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

function copyExampleTree(string $source, string $destination): void
{
    if (! is_dir($destination) && ! mkdir($destination, 0o777, true) && ! is_dir($destination)) {
        throw new RuntimeException("Unable to create {$destination}");
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );

    foreach ($items as $item) {
        $relative = substr($item->getPathname(), strlen($source) + 1);
        $top = strtok($relative, DIRECTORY_SEPARATOR);

        if (in_array($top, ['vendor', '.lake', '.formal-cache', 'build', '.phpunit.cache'], true)
            || $relative === 'composer.lock'
            || str_ends_with($relative, 'lake-manifest.json')
            || str_ends_with($relative, '.phpunit.result.cache')) {
            continue;
        }

        $target = $destination . '/' . $relative;

        if ($item->isDir()) {
            if (! is_dir($target)) {
                mkdir($target, 0o777, true);
            }
        } else {
            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0o777, true);
            }

            copy($item->getPathname(), $target);
            chmod($target, $item->getPerms() & 0o777);
        }
    }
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

    releaseFail('Composer executable was not found. Set FORMAL_COMPOSER=/path/to/composer (or composer.phar), run via a Composer script so COMPOSER_BINARY is available, or add composer/composer.phar to PATH.');
}

/**
 * @param  list<string>  $command
 * @param  array<string, string|false>|null  $environment
 */
function runCommand(array $command, string $cwd, int $timeout = 300, ?array $environment = null): Process
{
    $process = new Process($command, $cwd, $environment, null, $timeout);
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
        releaseFail('Command failed: ' . implode(' ', $command) . "\n" . $output);
    }

    return $output;
}

function writeStableApiSmokeTest(string $project): void
{
    $directory = $project . '/tests';
    if (! is_dir($directory) && ! mkdir($directory, 0o777, true) && ! is_dir($directory)) {
        releaseFail("Unable to create smoke test directory: {$directory}");
    }

    file_put_contents($directory . '/ReleaseSmokeTest.php', <<<'PHP'
<?php

declare(strict_types=1);

use Pest\Formal\Arithmetic\ArithmeticDifferentialSuite;
use Pest\Formal\Refund\ScenarioExporter;
use Pest\Formal\SelfVerification\SelfVerificationExporter;

it('resolves default runtime resources from the installed package', function (): void {
    $report = (new ArithmeticDifferentialSuite)->run();
    expect($report->isClean())->toBeTrue($report->describe());
    expect($report->totalCases)->toBe(324);
    expect($report->matchedCases)->toBe(324);

    $scenarios = (new ScenarioExporter)->export(7, 4);
    expect($scenarios->version)->toBe(1);
    expect($scenarios->seed)->toBe(7);
    expect($scenarios->scenario('seeded-7'))->not->toBeNull();

    $selfVerification = (new SelfVerificationExporter)->export();
    expect($selfVerification->version)->toBe(1);
    expect($selfVerification->translationSamples)->toHaveCount(4);
    expect($selfVerification->reportingSamples)->toHaveCount(17);
});

PHP);
}

/**
 * @param  list<array<string, mixed>>  $repositories
 */
function writeReleaseComposerJson(string $project, array $repositories): void
{
    file_put_contents(
        $project . '/composer.json',
        json_encode([
            'name' => 'pest-formal/release-smoke-' . basename(dirname($project)),
            'description' => 'Clean 1.0.0 release installation smoke fixture',
            'type' => 'project',
            'license' => 'MIT',
            'require' => [
                'php' => '^8.4',
                'pestphp/pest' => '~5.4.0',
                RELEASE_PACKAGE => RELEASE_VERSION,
            ],
            'repositories' => $repositories,
            'minimum-stability' => 'stable',
            'prefer-stable' => true,
            'config' => [
                'sort-packages' => true,
                'preferred-install' => 'dist',
                'allow-plugins' => ['pestphp/pest-plugin' => true],
            ],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
    );
}

function inspectArchive(string $archive): void
{
    if (! is_file($archive) || filesize($archive) === 0) {
        releaseFail("Dist archive was not created: {$archive}");
    }

    $size = filesize($archive);

    if ($size > MAX_ARCHIVE_BYTES) {
        releaseFail("Dist archive is unexpectedly large ({$size} bytes); packaging excludes are missing or incomplete.");
    }

    $entries = [];
    $developmentPath = '/home' . '/dev';

    try {
        $phar = new PharData($archive);
        $prefix = 'phar://' . $archive . '/';

        foreach (new RecursiveIteratorIterator($phar) as $file) {
            $path = $file->getPathname();

            if (! str_starts_with($path, $prefix)) {
                releaseFail("Unable to inspect archive entry path: {$path}");
            }

            $entry = str_replace('\\', '/', substr($path, strlen($prefix)));
            $entries[] = $entry;

            if ($file->isFile() && str_contains((string) $file->getContent(), $developmentPath)) {
                releaseFail("Dist archive contains a development machine path in: {$entry}");
            }
        }
    } catch (Throwable $exception) {
        releaseFail("Dist archive is not a readable zip file: {$archive} ({$exception->getMessage()})");
    }

    $required = [
        'composer.json',
        'LICENSE',
        'README.md',
        'CHANGELOG.md',
        'RELEASE_NOTES.md',
        'docs/manual.md',
        'docs/support-policy.md',
        'scripts/verify-self-theorems.php',
        'scripts/verify-examples.php',
        'bin/pest-formal',
        'src/Plugin.php',
        'src/Arithmetic/PhpArithmeticProbe.php',
        'src/Refund/ScenarioExporter.php',
        'src/SelfVerification/SelfVerificationExporter.php',
        'lakefile.toml',
        'lean-toolchain',
        'lean/Formal.lean',
        'lean/Formal/Refund.lean',
        'lean/Formal/Scenarios.lean',
        'lean/Formal/SelfVerification.lean',
        'lean/Formal/SelfVerificationFixture.lean',
        'fixtures/php-semantics/arithmetic-probe.php',
        'examples/manual/tests/ManualTest.php',
        'examples/manual/counterexample/property.php',
        'examples/manual/counterexample/witness.json',
        'examples/manual/counterexample/predicate.php',
        'examples/manual/scenarios/refund.json',
        'examples/manual/src/ManualRefundImplementation.php',
        'examples/manual/src/ManualRefundService.php',
        'examples/manual/lean/lean/Manual.lean',
    ];

    foreach ($required as $requiredEntry) {
        if (! in_array($requiredEntry, $entries, true)) {
            releaseFail("Dist archive is missing required runtime entry: {$requiredEntry}");
        }
    }

    $forbiddenPrefixes = [
        '.git/',
        '.github/',
        '.lake/',
        '.formal-cache/',
        '.phpunit.cache/',
        'build/',
        'vendor/',
        'tests/',
        'examples/refund/',
        'examples/ledger/',
        'examples/checkout/',
        'examples/orders/',
    ];
    $forbiddenSegments = [
        '/vendor/',
        '/.git/',
        '/.github/',
        '/.lake/',
        '/.formal-cache/',
        '/.phpunit.cache/',
        '/build/',
    ];

    foreach ($entries as $entry) {
        foreach ($forbiddenPrefixes as $prefix) {
            if (str_starts_with($entry, $prefix)) {
                releaseFail("Dist archive contains excluded path: {$entry}");
            }
        }

        foreach ($forbiddenSegments as $segment) {
            if (str_contains('/' . $entry, $segment)) {
                releaseFail("Dist archive contains excluded nested path: {$entry}");
            }
        }

        if (str_starts_with($entry, 'fixtures/') && $entry !== 'fixtures/php-semantics/arithmetic-probe.php') {
            releaseFail("Dist archive contains unexpected fixture path: {$entry}");
        }

        if (in_array($entry, ['composer.lock', 'phpunit.xml', '.gitignore', '.gitattributes'], true)) {
            releaseFail("Dist archive contains excluded root file: {$entry}");
        }
    }
}

function buildDistributionArchive(string $root, string $artifactDirectory): string
{
    if (! mkdir($artifactDirectory, 0o777, true) && ! is_dir($artifactDirectory)) {
        releaseFail('Unable to create artifact directory.');
    }

    $baseName = 'sanchous98-pest-plugin-formal-' . RELEASE_VERSION;
    $archive = $artifactDirectory . '/' . $baseName . '.zip';

    if (is_file($archive)) {
        unlink($archive);
    }

    $archiveOutput = requireSuccess([
        ...composerCommand(),
        'archive',
        '--format=zip',
        '--dir=' . $artifactDirectory,
        '--file=' . $baseName,
    ], $root, 180, ['COMPOSER_ROOT_VERSION' => RELEASE_VERSION]);

    if (! is_file($archive)) {
        releaseFail("Composer archive did not create the expected file: {$archive}\n{$archiveOutput}");
    }

    inspectArchive($archive);

    return $archive;
}

function installAndVerify(string $channel, string $project): void
{
    $install = runCommand([
        ...composerCommand(),
        'install',
        '--no-interaction',
        '--no-progress',
        '--prefer-dist',
    ], $project, 300);
    $installOutput = $install->getOutput() . $install->getErrorOutput();

    if ($install->getExitCode() !== 0) {
        releaseFail("Composer install failed for {$channel}:\n{$installOutput}");
    }

    $installed = json_decode((string) file_get_contents($project . '/vendor/composer/installed.json'), true, 512, JSON_THROW_ON_ERROR);
    $packages = is_array($installed['packages'] ?? null) ? $installed['packages'] : $installed;
    $foundVersion = null;

    foreach ($packages as $package) {
        if (is_array($package) && ($package['name'] ?? null) === RELEASE_PACKAGE) {
            $foundVersion = $package['version'] ?? null;
        }
    }

    if ($foundVersion !== RELEASE_VERSION) {
        releaseFail("Unexpected installed version for {$channel}: " . var_export($foundVersion, true));
    }

    $packageRoot = $project . '/vendor/' . RELEASE_PACKAGE;

    foreach ([
        'src/Plugin.php',
        'lakefile.toml',
        'lean-toolchain',
        'lean/Formal/Scenarios.lean',
        'lean/Formal/SelfVerificationFixture.lean',
        'fixtures/php-semantics/arithmetic-probe.php',
    ] as $requiredFile) {
        if (! is_file($packageRoot . '/' . $requiredFile)) {
            releaseFail("Installed package is missing required runtime file: {$requiredFile} ({$channel})");
        }
    }

    if (! is_file($project . '/vendor/bin/pest') || ! is_file($project . '/vendor/bin/pest-formal')) {
        releaseFail("Installed package binaries are missing for {$channel}.");
    }

    $plugins = json_decode((string) file_get_contents($project . '/vendor/pest-plugins.json'), true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($plugins) || ! in_array(\Pest\Formal\Plugin::class, $plugins, true)) {
        releaseFail("Plugin registration is missing for {$channel}.");
    }

    $pest = requireSuccess([
        PHP_BINARY,
        $project . '/vendor/bin/pest',
        '--colors=never',
    ], $project, 360);

    foreach ([
        'Lean proof Manual.cap',
        'Lean proof non-negative stays non-negative',
        'Counterexample manual off-by-one witness',
        'Conformance manual refund scenarios',
        'Conformance: 1/1 scenarios, 2/2 steps passed, 0 failures',
        'separate from Lean theorem proofs',
        'resolves default runtime resources from the installed package',
    ] as $expected) {
        if (! str_contains($pest, $expected)) {
            releaseFail("{$channel} proof/conformance/API smoke output is missing: {$expected}\n{$pest}");
        }
    }

    $replay = requireSuccess([
        PHP_BINARY,
        $project . '/vendor/bin/pest-formal',
        'replay',
        '--spec=' . $project . '/counterexample/property.php',
        '--witness=' . $project . '/counterexample/witness.json',
        '--php=' . $project . '/counterexample/predicate.php',
        '--budget=200',
    ], $project, 120);

    if (! str_contains($replay, 'Status: refuted')) {
        releaseFail("{$channel} counterexample replay smoke failed:\n{$replay}");
    }

    if ($channel === 'dist archive') {
        $packageRoot = $project . '/vendor/' . RELEASE_PACKAGE;

        $direct = requireSuccess([
            PHP_BINARY,
            $packageRoot . '/scripts/verify-examples.php',
            '--run',
            '--clean',
        ], $packageRoot, 60);

        if (! str_contains($direct, 'repository-only validation skipped for installed distribution')) {
            releaseFail("Installed dist script did not report repository-only skip cleanly:\n{$direct}");
        }

        $viaComposer = requireSuccess([
            ...composerCommand(),
            'validate:examples',
        ], $packageRoot, 60);

        if (! str_contains($viaComposer, 'repository-only validation skipped for installed distribution')) {
            releaseFail("Installed dist composer validate:examples did not report repository-only skip cleanly:\n{$viaComposer}");
        }

        echo "Installed dist: repository-only validate:examples skipped cleanly.\n";
    }

    echo ucfirst($channel) . " install: proof, conformance, replay and default-path stable API smoke tests passed.\n";
}

try {
    $package = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

    if (($package['name'] ?? null) !== RELEASE_PACKAGE) {
        releaseFail('composer.json package name is not ' . RELEASE_PACKAGE);
    }

    if (($package['license'] ?? null) !== 'MIT') {
        releaseFail('composer.json license is not MIT');
    }

    $expectedRepository = 'https://github.com/andreapalladiokiv/pest-plugin-formal';

    if (($package['homepage'] ?? null) !== $expectedRepository) {
        releaseFail('composer.json homepage does not point to the canonical repository.');
    }

    foreach ([
        'issues' => $expectedRepository . '/issues',
        'source' => $expectedRepository,
        'docs' => $expectedRepository . '/tree/main/docs',
    ] as $supportKey => $supportUrl) {
        if (($package['support'][$supportKey] ?? null) !== $supportUrl) {
            releaseFail("composer.json support.{$supportKey} does not point to the canonical repository.");
        }
    }

    if (! is_file($root . '/examples/manual/tests/ManualTest.php')) {
        releaseFail('The shipped examples/manual consumer project is missing.');
    }

    removeTree($workDirectory);
    mkdir($workDirectory, 0o777, true);

    $pathProject = $workDirectory . '/path/project';
    copyExampleTree($root . '/examples/manual', $pathProject);
    writeStableApiSmokeTest($pathProject);
    writeReleaseComposerJson($pathProject, [[
        'type' => 'path',
        'url' => $root,
        'options' => [
            'symlink' => true,
            'versions' => [RELEASE_PACKAGE => RELEASE_VERSION],
        ],
    ]]);
    installAndVerify('path repository', $pathProject);

    $artifactDirectory = $workDirectory . '/dist/artifacts';
    $archive = buildDistributionArchive($root, $artifactDirectory);
    $archiveSize = filesize($archive);

    $distProject = $workDirectory . '/dist/project';
    copyExampleTree($root . '/examples/manual', $distProject);
    writeStableApiSmokeTest($distProject);
    $distPackage = $package;
    unset($distPackage['repositories'], $distPackage['archive']);
    $distPackage['version'] = RELEASE_VERSION;
    $encodedArchivePath = implode('/', array_map('rawurlencode', explode('/', (string) realpath($archive))));
    $distPackage['dist'] = [
        'type' => 'zip',
        'url' => 'file://' . $encodedArchivePath,
    ];
    writeReleaseComposerJson($distProject, [[
        'type' => 'package',
        'package' => $distPackage,
    ]]);
    installAndVerify('dist archive', $distProject);

    $sha256 = hash_file('sha256', $archive);
    echo "Release " . RELEASE_VERSION . " candidate validated from path repository and real composer dist archive in clean fixtures.\n";
    echo "Dist archive: {$archive} ({$archiveSize} bytes, sha256 {$sha256})\n";
    echo "Publication, GitHub release and v1.0.0 tagging remain BLOCKED pending maintainer authorization; issue #33 was closed prematurely and needs reopening.\n";
    exit(0);
} catch (Throwable $exception) {
    releaseFail($exception->getMessage());
}
