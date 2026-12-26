<?php

declare(strict_types=1);

use Pest\Formal\Tests\Support\Tools;

it('allows Pest 5.4 and later in the package and keeps fixtures on the tested 5.4.x series', function (): void {
    $root = Tools::root();
    $manifests = array_merge(
        [$root . '/composer.json'],
        glob($root . '/fixtures/*/composer.json') ?: [],
        glob($root . '/fixtures/*/*/composer.json') ?: [],
        glob($root . '/examples/*/composer.json') ?: [],
    );

    expect($manifests)->not->toBeEmpty();

    foreach (array_unique($manifests) as $manifest) {
        if (! is_file($manifest)) {
            continue;
        }

        $composer = json_decode((string) file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
        expect($composer['require']['pestphp/pest'] ?? null)
            ->toBe($manifest === $root . '/composer.json' ? '^5.4' : '~5.4.0', $manifest);

        if ($manifest !== $root . '/composer.json') {
            expect($composer['require']['sanchous98/pest-plugin-formal'] ?? null)->toBe('1.0.0', $manifest);
        }

        foreach ($composer['repositories'] ?? [] as $repository) {
            if (($repository['type'] ?? null) === 'path') {
                expect($repository['options']['versions']['sanchous98/pest-plugin-formal'] ?? null)
                    ->toBe('1.0.0', $manifest);
            }
        }
    }

    foreach (['docs/manual.md', 'RELEASE_NOTES.md', 'docs/release-candidate.md'] as $document) {
        $contents = (string) file_get_contents($root . '/' . $document);
        expect($contents)->not->toContain('"pestphp/pest": "^5.4"', $document);
    }

    $check = Tools::run([
        PHP_BINARY,
        $root . '/scripts/check-toolchain.php',
        '--skip-lean',
    ], $root, 60);
    $output = $check->getOutput() . $check->getErrorOutput();

    expect($check->getExitCode())->toBe(0, $output);
    expect($output)->toContain('Resolved Pest: v5.4.0 (tested 5.4.x)');
    expect($output)->toContain('Toolchain compatibility check passed.');
});

it('refuses a Pest series other than the one asked for', function (string $series, string $message): void {
    $check = Tools::run([
        PHP_BINARY,
        Tools::root() . '/scripts/check-toolchain.php',
        '--skip-lean',
        '--pest=' . $series,
    ], Tools::root(), 60);
    $output = $check->getOutput() . $check->getErrorOutput();

    expect($check->getExitCode())->toBe(1, $output);
    expect($output)->toContain($message);
})->with([
    'tested, but not installed here' => ['5.5', 'must be in tested 5.5.x series; found v5.4.0'],
    'not tested' => ['5.3', '--pest must be one of 5.4, 5.5.'],
]);

it('verifies resolved Pest 5.4.x and the pinned Lean 4.37.1 pair', function (): void {
    $process = Tools::run([
        PHP_BINARY,
        Tools::root() . '/scripts/check-toolchain.php',
    ], Tools::root(), 60);
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);
    expect($output)->toContain('Resolved Pest: v5.4.0 (tested 5.4.x)');
    expect($output)->toContain('Pinned Lean: leanprover/lean4:v4.37.1');
    expect($output)->toContain('verified 4.37.1');
})->group('lean');
