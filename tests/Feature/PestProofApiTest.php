<?php

declare(strict_types=1);

use Pest\Formal\Proof\ProofDefinition;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\VerificationStatus;
use Symfony\Component\Process\Process;

uses()->group('lean');

function quickstartFixture(string $variant): string
{
    return Tools::root() . '/fixtures/quickstart/' . $variant;
}

function ensureQuickstartInstalled(string $fixture): void
{
    if (is_file($fixture . '/vendor/bin/pest')) {
        return;
    }

    $install = Tools::run([
        ...Tools::composerCommand(),
        'install',
        '--no-interaction',
        '--no-progress',
        '--prefer-dist',
    ], $fixture, 300);

    expect($install->getExitCode())->toBe(0, $install->getOutput() . $install->getErrorOutput());
}

/**
 * @param  list<string>  $arguments
 */
function runQuickstartPest(string $fixture, array $arguments = []): Process
{
    ensureQuickstartInstalled($fixture);

    return Tools::run([
        PHP_BINARY,
        $fixture . '/vendor/bin/pest',
        '--colors=never',
        ...$arguments,
    ], $fixture, 180);
}

it('runs the README quickstart proof example from its documented project directory', function (): void {
    $root = Tools::root();
    $readme = (string) file_get_contents($root . '/README.md');

    expect(preg_match('/```php\s+(?<snippet>.*?prove\(\'Formal\.smoke\'\).*?)```/s', $readme, $matches))->toBe(1);
    $snippet = $matches['snippet'];

    expect(preg_match("/->in\(__DIR__\.'([^']+)'\)/", $snippet, $pathMatch))->toBe(1);
    $projectDirectory = realpath($root . '/tests/' . $pathMatch[1]);

    expect($projectDirectory)->toBe(realpath($root));
    expect(is_file($projectDirectory . '/lean-toolchain'))->toBeTrue();
    expect(is_file($projectDirectory . '/lakefile.toml'))->toBeTrue();
    expect(is_file($projectDirectory . '/lean/Formal/Basic.lean'))->toBeTrue();

    expect(preg_match("/prove\('([^']+)'\)/", $snippet, $declarationMatch))->toBe(1);
    expect(preg_match("/->module\('([^']+)'\)/", $snippet, $moduleMatch))->toBe(1);
    expect(preg_match("/->expect\('([^']+)'\)/", $snippet, $expectMatch))->toBe(1);

    $definition = new ProofDefinition($declarationMatch[1]);
    $definition
        ->in($projectDirectory)
        ->module($moduleMatch[1])
        ->expect($expectMatch[1]);
    $result = $definition->verify();

    expect($result->status)->toBe(VerificationStatus::Verified, $result->describe());
    expect($result->isVerified())->toBeTrue();
    expect($result->expectedProposition)->toBe($expectMatch[1]);
});

it('verifies named proofs and leaves ordinary tests passing in the green fixture', function (): void {
    $process = runQuickstartPest(quickstartFixture('green'));
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);
    expect($output)->toContain('Lean proof Demo.cap');
    expect($output)->toContain('Lean proof Demo.addZero');
    expect($output)->toContain('ordinary Pest tests alongside proof checks');
});

it('filters proof tests and ordinary tests with Pest filters', function (): void {
    $fixture = quickstartFixture('green');

    $proofOnly = runQuickstartPest($fixture, ['--filter=Demo.cap']);
    $proofOutput = $proofOnly->getOutput() . $proofOnly->getErrorOutput();

    expect($proofOnly->getExitCode())->toBe(0, $proofOutput);
    expect($proofOutput)->toContain('Lean proof Demo.cap');
    expect($proofOutput)->not->toContain('Demo.addZero');
    expect($proofOutput)->not->toContain('ordinary Pest tests');

    $ordinaryOnly = runQuickstartPest($fixture, ['--filter=ordinary Pest tests']);
    $ordinaryOutput = $ordinaryOnly->getOutput() . $ordinaryOnly->getErrorOutput();

    expect($ordinaryOnly->getExitCode())->toBe(0, $ordinaryOutput);
    expect($ordinaryOutput)->toContain('ordinary Pest tests alongside proof checks');
    expect($ordinaryOutput)->not->toContain('Lean proof Demo.cap');
});

it('fails every required unverified proof and reports diagnostics in the red fixture', function (): void {
    $process = runQuickstartPest(quickstartFixture('red'));
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(1, $output);

    expect($output)->toContain('Theorem: Demo.unfinished');
    expect($output)->toContain('Status: disallowed_axiom');
    expect($output)->toContain('Disallowed axioms: sorryAx');

    expect($output)->toContain('Theorem: Demo.missing');
    expect($output)->toContain('Status: declaration_not_found');

    expect($output)->toContain('Theorem: Demo.other');
    expect($output)->toContain('Status: statement_mismatch');
    expect($output)->toContain('Expected proposition "2 + 2 = 5" does not match theorem type "2 + 2 = 4"');

    expect($output)->toContain('Theorem: Broken.failed');
    expect($output)->toContain('Status: elaboration_failed');
    expect($output)->toContain('Broken.lean:4:');

    expect($output)->toContain('Lean proof Demo.ok');
    expect($output)->toContain('ordinary tests remain unaffected by rejected proofs');
    expect(substr_count($output, 'ProofVerificationFailed'))->toBeGreaterThanOrEqual(4);
});

it('validates proof configuration before invoking Lean', function (): void {
    expect(fn() => (new ProofDefinition('Demo.cap'))->in(''))->toThrow(InvalidArgumentException::class);
    expect(fn() => (new ProofDefinition('Demo.cap'))->module(''))->toThrow(InvalidArgumentException::class);
    expect(fn() => (new ProofDefinition('Demo.cap'))->timeout(0))->toThrow(InvalidArgumentException::class);
    expect(fn() => (new ProofDefinition('NoDot'))->verify())->toThrow(InvalidArgumentException::class);
});
