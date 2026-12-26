<?php

declare(strict_types=1);

use Pest\Formal\Tests\Support\Tools;

it('prepares the 1.0.0 release notes, changelog and explicitly blocked checklist without tagging or publishing', function (): void {
    $root = Tools::root();
    $composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

    $canonicalRepository = 'https://github.com/andreapalladiokiv/pest-plugin-formal';

    expect($composer['name'])->toBe('sanchous98/pest-plugin-formal');
    expect($composer)->not->toHaveKey('version');
    expect($composer['license'])->toBe('MIT');
    expect($composer['homepage'] ?? '')->toBe($canonicalRepository);
    expect($composer['support']['source'] ?? '')->toBe($canonicalRepository);
    expect($composer['support']['issues'] ?? '')->toBe($canonicalRepository . '/issues');
    expect($composer['support']['docs'] ?? '')->toBe($canonicalRepository . '/tree/main/docs');
    expect($composer['archive']['exclude'] ?? [])->toContain('vendor')
        ->toContain('/fixtures')
        ->toContain('!/fixtures/php-semantics/arithmetic-probe.php');
    expect(file_exists($root . '/.gitattributes'))->toBeTrue();
    expect((string) file_get_contents($root . '/fixtures/release-1.0/validate.php'))
        ->toContain("'archive'")
        ->toContain('--format=zip')
        ->not->toContain("'-qr'");

    $changelog = (string) file_get_contents($root . '/CHANGELOG.md');
    expect($changelog)->toContain('## [1.0.0]')
        ->toContain('NOT TAGGED OR PUBLISHED')
        ->toContain('## [1.0.0-RC.1]')
        ->toContain('Deferred / Known limitations');

    $notes = (string) file_get_contents($root . '/RELEASE_NOTES.md');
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
        '`v1.0.0` git tag',
        'canonical repository',
        'andreapalladiokiv/pest-plugin-formal',
        'main',
        '#33',
        'needs reopening',
    ] as $expected) {
        expect($notes)->toContain($expected);
    }

    expect($notes)->not->toContain('no branch has been')->not->toContain('no branch was');

    $checklist = (string) file_get_contents($root . '/docs/release-checklist.md');
    foreach ([
        'Status: **BLOCKED — DO NOT TAG OR PUBLISH**',
        '## Confirmed decisions',
        '## Unresolved blockers',
        '## Maintainer instructions (ONLY after explicit authorization)',
        'sanchous98/pest-plugin-formal',
        'MIT',
        'No publication to Packagist or any registry',
        'No `v1.0.0` tag or GitHub release created',
        'No publication authorization',
        'No registry/channel decision and no credentials',
        'git tag -a v1.0.0',
        'composer require sanchous98/pest-plugin-formal:1.0.0',
        'canonical repository',
        'andreapalladiokiv/pest-plugin-formal',
        'closed prematurely',
        'needs reopening',
        '#31',
        '#32',
        '#33',
        '#34',
    ] as $expected) {
        expect($checklist)->toContain($expected);
    }

    expect($checklist)->not->toContain('Prepared state: no push')
        ->not->toContain('No `v1.0.0` tag created** (and no push)')
        ->not->toContain('because no push is authorized');

    $quickstart = (string) file_get_contents($root . '/docs/quickstart.md');
    expect($quickstart)->not->toContain('installs `1.0.0-RC.1`')
        ->toContain('release-1-0')
        ->toContain('real `composer archive`');
    $readme = (string) file_get_contents($root . '/README.md');
    expect($readme)->toContain("prove('Formal.smoke')")
        ->toContain("->module('Formal.Basic')")
        ->toContain('andreapalladiokiv/pest-plugin-formal')
        ->toContain('sanchous98/pest-plugin-formal');

    $manual = (string) file_get_contents($root . '/docs/manual.md');
    expect($manual)->toContain('prepared candidate version is `1.0.0`')
        ->toContain('release-checklist.md');
});

it('validates the exact 1.0.0 candidate from path repository and dist archive clean fixtures', function (): void {
    $workDirectory = Tools::root() . '/build/tests/release-1.0';
    $process = Tools::run([
        PHP_BINARY,
        Tools::root() . '/fixtures/release-1.0/validate.php',
        '--work-dir=' . $workDirectory,
    ], Tools::root(), 360);
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);
    expect($output)->toContain('Release 1.0.0 candidate validated from path repository and real composer dist archive in clean fixtures.');
    expect($output)->toContain('Path repository install: proof, conformance, replay and default-path stable API smoke tests passed.');
    expect($output)->toContain('Dist archive install: proof, conformance, replay and default-path stable API smoke tests passed.');
    expect($output)->toContain('Installed dist: repository-only validate:examples skipped cleanly.');
    expect($output)->toContain('Publication, GitHub release and v1.0.0 tagging remain BLOCKED pending maintainer authorization; issue #33 was closed prematurely and needs reopening.');
    expect($output)->toContain('Dist archive:');
    expect($output)->toContain('sha256');
    expect($output)->toMatch('/Dist archive: .+ \(\d+ bytes, sha256 [0-9a-f]{64}\)/');
    expect(preg_match('/Dist archive: .+ \((\d+) bytes, sha256 [0-9a-f]{64}\)/', $output, $archiveMatch))->toBe(1);
    expect((int) $archiveMatch[1])->toBeLessThan(2 * 1024 * 1024);
    expect(is_file($workDirectory . '/path/project/vendor/bin/pest-formal'))->toBeTrue();
    expect(is_file($workDirectory . '/dist/project/vendor/sanchous98/pest-plugin-formal/src/Plugin.php'))->toBeTrue();
})->group('lean');

it('documents the canonical main repository and vendor decision without review-branch or local-commit notes', function (): void {
    $root = Tools::root();
    $canonicalRepository = 'https://github.com/andreapalladiokiv/pest-plugin-formal';
    $documents = [
        'README.md',
        'RELEASE_NOTES.md',
        'docs/manual.md',
        'docs/release-candidate.md',
        'docs/release-checklist.md',
        'docs/support-policy.md',
        'docs/api-stability.md',
    ];

    foreach ($documents as $document) {
        $contents = (string) file_get_contents($root . '/' . $document);
        expect($contents)->not->toContain('agent/pest-formal-1.0')
            ->not->toContain('Sanchous98/pest-plugin-formal')
            ->not->toContain('review branch')
            ->not->toContain('review fork')
            ->not->toContain('pushed to the fork')
            ->not->toContain('unpushed')
            ->not->toContain('latest local fix');
    }

    $readme = (string) file_get_contents($root . '/README.md');
    expect($readme)->toContain($canonicalRepository)
        ->toContain('main')
        ->toContain('sanchous98/pest-plugin-formal')
        ->toContain('not released yet')
        ->toContain('docs/release-checklist.md');

    $manual = (string) file_get_contents($root . '/docs/manual.md');
    expect($manual)->toContain($canonicalRepository)
        ->toContain('sanchous98/pest-plugin-formal')
        ->toContain('#33');

    $notes = (string) file_get_contents($root . '/RELEASE_NOTES.md');
    expect($notes)->toContain($canonicalRepository)
        ->toContain('closed prematurely')
        ->toContain('needs reopening');

    $candidate = (string) file_get_contents($root . '/docs/release-candidate.md');
    expect($candidate)->toContain($canonicalRepository)
        ->toContain('main')
        ->toContain('closed prematurely')
        ->toContain('needs reopening');

    $checklist = (string) file_get_contents($root . '/docs/release-checklist.md');
    expect($checklist)->toContain($canonicalRepository)
        ->toContain('Composer vendor: `sanchous98` (retained by explicit decision; not renamed)')
        ->toContain('#33')
        ->toContain('closed prematurely')
        ->toContain('needs reopening');

    $policy = (string) file_get_contents($root . '/docs/support-policy.md');
    expect($policy)->toContain($canonicalRepository)
        ->toContain('sanchous98/pest-plugin-formal')
        ->toContain('closed as completed prematurely')
        ->toContain('reopening');

    $stability = (string) file_get_contents($root . '/docs/api-stability.md');
    expect($stability)->toContain($canonicalRepository)
        ->toContain('sanchous98/pest-plugin-formal')
        ->toContain('#33')
        ->toContain('needs reopening');

    foreach (['examples/checkout', 'examples/ledger', 'examples/orders', 'examples/refund'] as $example) {
        $lock = (string) file_get_contents($root . '/' . $example . '/composer.lock');
        expect($lock)->toContain($canonicalRepository)
            ->not->toContain('Sanchous98/pest-plugin-formal')
            ->not->toContain('agent/pest-formal-1.0');
    }
});
