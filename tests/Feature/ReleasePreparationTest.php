<?php

declare(strict_types=1);

use Pest\Formal\Tests\Support\Tools;

it('prepares the 1.0.0 release notes, changelog and explicitly blocked checklist without tagging or publishing', function (): void {
    $root = Tools::root();
    $composer = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($composer['name'])->toBe('sanchous98/pest-plugin-formal');
    expect($composer)->not->toHaveKey('version');
    expect($composer['license'])->toBe('MIT');
    expect($composer['homepage'] ?? '')->toBe('https://github.com/Sanchous98/pest-plugin-formal');
    expect($composer['support']['source'] ?? '')->toBe('https://github.com/Sanchous98/pest-plugin-formal');
    expect($composer['support']['issues'] ?? '')->toContain('Sanchous98/pest-plugin-formal/issues');
    expect($composer['archive']['exclude'] ?? [])->toContain('vendor')
        ->toContain('/fixtures')
        ->toContain('!/fixtures/php-semantics/arithmetic-probe.php');
    expect(file_exists($root.'/.gitattributes'))->toBeTrue();
    expect((string) file_get_contents($root.'/fixtures/release-1.0/validate.php'))
        ->toContain("'archive'")
        ->toContain('--format=zip')
        ->not->toContain("'-qr'");

    $changelog = (string) file_get_contents($root.'/CHANGELOG.md');
    expect($changelog)->toContain('## [1.0.0]')
        ->toContain('NOT TAGGED OR PUBLISHED')
        ->toContain('## [1.0.0-RC.1]')
        ->toContain('Deferred / Known limitations');

    $notes = (string) file_get_contents($root.'/RELEASE_NOTES.md');
    foreach ([
        'Pest Formal 1.0.0',
        'NOT TAGGED OR PUBLISHED',
        '## Highlights',
        '## Changes since 1.0.0-RC.1',
        '## Install and verify',
        'php fixtures/release-1.0/validate.php',
        '## Known limitations',
        'sanchous98/pest-plugin-formal',
        'MIT',
        'no Packagist or any other registry',
        'Automatic PHP source translation is no-go',
        'pushed to the fork',
        '`v1.0.0` git tag',
        'upstream project',
    ] as $expected) {
        expect($notes)->toContain($expected);
    }

    expect($notes)->not->toContain('no branch has been')->not->toContain('no branch was');

    $checklist = (string) file_get_contents($root.'/docs/release-checklist.md');
    foreach ([
        'Status: **BLOCKED — DO NOT TAG OR PUBLISH**',
        '## Confirmed decisions',
        '## Unresolved blockers',
        '## Maintainer instructions (ONLY after explicit authorization)',
        'sanchous98/pest-plugin-formal',
        'MIT',
        'No publication to Packagist or any registry',
        'No `v1.0.0` tag created',
        'No publication authorization',
        'No registry/channel decision and no credentials',
        'git tag -a v1.0.0',
        'composer require sanchous98/pest-plugin-formal:1.0.0',
        'pushed to the fork for review',
        'Sanchous98/pest-plugin-formal',
        'andreapalladiokiv/pest-plugin-formal',
        '#31',
        '#32',
        '#34',
    ] as $expected) {
        expect($checklist)->toContain($expected);
    }

    expect($checklist)->not->toContain('Prepared state: no push')
        ->not->toContain('No `v1.0.0` tag created** (and no push)')
        ->not->toContain('because no push is authorized');

    $quickstart = (string) file_get_contents($root.'/docs/quickstart.md');
    expect($quickstart)->not->toContain('installs `1.0.0-RC.1`')
        ->toContain('release-1-0')
        ->toContain('real `composer archive`');
    $readme = (string) file_get_contents($root.'/README.md');
    expect($readme)->toContain("prove('Formal.smoke')")
        ->toContain("->module('Formal.Basic')")
        ->toContain('Sanchous98/pest-plugin-formal');

    $manual = (string) file_get_contents($root.'/docs/manual.md');
    expect($manual)->toContain('prepared candidate version is `1.0.0`')
        ->toContain('release-checklist.md');
});

it('validates the exact 1.0.0 candidate from path repository and dist archive clean fixtures', function (): void {
    $workDirectory = Tools::root().'/build/tests/release-1.0';
    $process = Tools::run([
        PHP_BINARY,
        Tools::root().'/fixtures/release-1.0/validate.php',
        '--work-dir='.$workDirectory,
    ], Tools::root(), 360);
    $output = $process->getOutput().$process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);
    expect($output)->toContain('Release 1.0.0 candidate validated from path repository and real composer dist archive in clean fixtures.');
    expect($output)->toContain('Path repository install: proof, conformance, replay and default-path stable API smoke tests passed.');
    expect($output)->toContain('Dist archive install: proof, conformance, replay and default-path stable API smoke tests passed.');
    expect($output)->toContain('Installed dist: repository-only validate:examples skipped cleanly.');
    expect($output)->toContain('Publication and v1.0.0 tagging remain BLOCKED pending maintainer authorization.');
    expect($output)->toContain('Dist archive:');
    expect($output)->toContain('sha256');
    expect($output)->toMatch('/Dist archive: .+ \(\d+ bytes, sha256 [0-9a-f]{64}\)/');
    expect(preg_match('/Dist archive: .+ \((\d+) bytes, sha256 [0-9a-f]{64}\)/', $output, $archiveMatch))->toBe(1);
    expect((int) $archiveMatch[1])->toBeLessThan(2 * 1024 * 1024);
    expect(is_file($workDirectory.'/path/project/vendor/bin/pest-formal'))->toBeTrue();
    expect(is_file($workDirectory.'/dist/project/vendor/sanchous98/pest-plugin-formal/src/Plugin.php'))->toBeTrue();
})->group('lean');
