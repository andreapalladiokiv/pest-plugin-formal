<?php

declare(strict_types=1);

use Pest\Formal\Tests\Support\Tools;

it('validates installation, first proof, counterexample replay and conformance in the clean manual fixture', function (): void {
    $workDirectory = Tools::root() . '/build/tests/manual-fixture';
    $process = Tools::run([
        PHP_BINARY,
        Tools::root() . '/fixtures/manual/validate.php',
        '--work-dir=' . $workDirectory,
    ], Tools::root(), 300);
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);
    expect($output)->toContain('1.0 manual clean fixture validated for');
    expect($output)->toContain('installation, first proof, counterexample replay and conformance passed.');
    expect($output)->toContain('(path repository)');
    expect($output)->toContain('(dist archive)');
    expect(is_file($workDirectory . '/project/vendor/bin/pest'))->toBeTrue();
    expect(is_file($workDirectory . '/project/vendor/bin/pest-formal'))->toBeTrue();
    expect(is_file($workDirectory . '/project/vendor/pest-plugins.json'))->toBeTrue();
    expect(is_file($workDirectory . '/dist/project/vendor/bin/pest'))->toBeTrue();
    expect(is_file($workDirectory . '/dist/project/vendor/sanchous98/pest-plugin-formal/src/Plugin.php'))->toBeTrue();
})->group('lean');

it('builds and proves the literal manual first-proof layout from a clean project', function (): void {
    $root = Tools::root();
    $manual = (string) file_get_contents($root . '/docs/manual.md');

    expect($manual)
        ->toContain('-- lean/lean/Manual.lean')
        ->toContain('srcDir = "lean"')
        ->toContain('lean/lean/Manual.lean')
        ->not->toContain('-- lean/Manual.lean');

    $project = Tools::buildDirectory('manual-first-proof') . '/project';
    Tools::ensureDirectory($project . '/lean/lean');
    Tools::ensureDirectory($project . '/tests');

    file_put_contents($project . '/lean/lean/Manual.lean', <<<'LEAN'
namespace Manual

theorem cap : 2 + 2 = 4 := by
  omega

end Manual

LEAN);
    file_put_contents($project . '/lean/lakefile.toml', <<<'TOML'
name = "manual"
version = "0.1.0"
defaultTargets = ["Manual"]

[[lean_lib]]
name = "Manual"
srcDir = "lean"

TOML);
    file_put_contents($project . '/lean/lean-toolchain', "leanprover/lean4:v4.37.1\n");
    file_put_contents($project . '/tests/ManualProofTest.php', <<<'PHP'
<?php

declare(strict_types=1);

use function Pest\Formal\prove;

prove('Manual.cap')
    ->in(__DIR__.'/../lean')
    ->expect('2 + 2 = 4')
    ->timeout(120);

PHP);

    $build = Tools::run(['lake', 'build', 'Manual'], $project . '/lean', 180);
    expect($build->getExitCode())->toBe(0, $build->getOutput() . $build->getErrorOutput());

    file_put_contents($project . '/composer.json', json_encode([
        'name' => 'pest-formal/manual-first-proof',
        'description' => 'Literal manual first-proof clean project',
        'type' => 'project',
        'license' => 'MIT',
        'require' => [
            'php' => '^8.4',
            'pestphp/pest' => '~5.4.0',
            'sanchous98/pest-plugin-formal' => '1.0.0',
        ],
        'repositories' => [[
            'type' => 'path',
            'url' => $root,
            'options' => [
                'symlink' => true,
                'versions' => ['sanchous98/pest-plugin-formal' => '1.0.0'],
            ],
        ]],
        'minimum-stability' => 'stable',
        'prefer-stable' => true,
        'config' => [
            'sort-packages' => true,
            'preferred-install' => 'dist',
            'allow-plugins' => ['pestphp/pest-plugin' => true],
        ],
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

    $install = Tools::run([
        ...Tools::composerCommand(),
        'install',
        '--no-interaction',
        '--no-progress',
        '--prefer-dist',
    ], $project, 300);
    expect($install->getExitCode())->toBe(0, $install->getOutput() . $install->getErrorOutput());

    $pest = Tools::run([PHP_BINARY, $project . '/vendor/bin/pest', '--colors=never'], $project, 180);
    $pestOutput = $pest->getOutput() . $pest->getErrorOutput();
    expect($pest->getExitCode())->toBe(0, $pestOutput);
    expect($pestOutput)->toContain('Lean proof Manual.cap');
})->group('lean');

it('documents the 1.0 manual, support policy, troubleshooting and metadata decisions', function (): void {
    $root = Tools::root();
    $composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    $license = (string) file_get_contents($root . '/LICENSE');

    expect($composer['name'])->toBe('sanchous98/pest-plugin-formal');
    expect($composer['license'])->toBe('MIT');
    expect($license)->toContain('MIT License');
    expect($composer['support']['issues'] ?? '')->toContain('pest-plugin-formal');
    expect($composer['support']['source'] ?? '')->toContain('pest-plugin-formal');
    expect($composer['scripts']['validate:manual'] ?? '')->toContain('fixtures/manual/validate.php');

    $manual = (string) file_get_contents($root . '/docs/manual.md');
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

    $policy = (string) file_get_contents($root . '/docs/support-policy.md');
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

    $troubleshooting = (string) file_get_contents($root . '/docs/troubleshooting.md');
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

    $contributing = (string) file_get_contents($root . '/CONTRIBUTING.md');
    expect($contributing)->toContain('## Contribution policy')->toContain('MIT license')->toContain('Never commit to `main`');

    $manualExampleFiles = [
        'lean/lean/Manual.lean',
        'lean/lakefile.toml',
        'lean/lean-toolchain',
        'counterexample/property.php',
        'counterexample/witness.json',
        'counterexample/predicate.php',
        'scenarios/refund.json',
        'src/ManualRefundImplementation.php',
        'src/ManualRefundService.php',
        'tests/ManualTest.php',
    ];

    foreach ($manualExampleFiles as $relative) {
        expect(is_file($root . '/examples/manual/' . $relative))->toBeTrue($relative);
        expect(file_get_contents($root . '/examples/manual/' . $relative))
            ->toBe(file_get_contents($root . '/fixtures/manual/' . $relative), $relative);
    }

    expect($manual)
        ->toContain('vendor/sanchous98/pest-plugin-formal/examples/manual')
        ->toContain('$replayCommand = sprintf(')
        ->toContain('composer validate:manual')
        ->toContain('repository-only');
});
