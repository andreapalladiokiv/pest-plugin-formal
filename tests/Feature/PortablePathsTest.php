<?php

declare(strict_types=1);

use Pest\Formal\Tests\Support\Tools;

it('keeps development machine paths out of tracked files', function (): void {
    $root = Tools::root();
    $developmentPath = '/home' . '/dev';
    $git = Tools::run(['git', 'ls-files', '-z'], $root, 60);

    expect($git->getExitCode())->toBe(0, $git->getErrorOutput());

    $files = array_values(array_filter(
        explode("\0", $git->getOutput()),
        static fn(string $file): bool => $file !== '',
    ));
    expect($files)->not->toBeEmpty();

    $matches = [];

    foreach ($files as $file) {
        $path = $root . '/' . $file;

        if (! is_file($path)) {
            continue;
        }

        $contents = file_get_contents($path);

        if ($contents === false || ! str_contains($contents, $developmentPath)) {
            continue;
        }

        $lines = preg_split('/\R/', $contents);

        foreach ($lines === false ? [] : $lines as $index => $line) {
            if (str_contains($line, $developmentPath)) {
                $matches[] = $file . ':' . ($index + 1);
            }
        }
    }

    expect($matches)->toBe([], 'Development machine path found in: ' . implode(', ', $matches));
});

it('resolves Composer for tests from FORMAL_COMPOSER, COMPOSER_BINARY or PATH', function (): void {
    $directory = Tools::buildDirectory('tools-composer-resolution');
    $bin = $directory . '/bin';
    Tools::ensureDirectory($bin);
    $configured = $directory . '/configured-composer';
    $composerBinary = $directory . '/composer-binary';
    $pathComposer = $bin . '/composer';
    $phar = $directory . '/composer.phar';

    foreach ([$configured, $composerBinary, $pathComposer] as $script) {
        file_put_contents($script, "#!/bin/sh\nexit 0\n");
        chmod($script, 0o755);
    }

    file_put_contents($phar, "<?php\n");

    $originalFormal = getenv('FORMAL_COMPOSER');
    $originalComposerBinary = getenv('COMPOSER_BINARY');
    $originalPath = getenv('PATH');

    try {
        putenv('FORMAL_COMPOSER=' . $configured);
        putenv('COMPOSER_BINARY=' . $composerBinary);
        putenv('PATH=' . $bin . PATH_SEPARATOR . (is_string($originalPath) && $originalPath !== '' ? $originalPath : '/usr/bin:/bin'));
        expect(Tools::composerCommand())->toBe([$configured]);

        putenv('FORMAL_COMPOSER');
        expect(Tools::composerCommand())->toBe([$composerBinary]);

        putenv('COMPOSER_BINARY');
        expect(Tools::composerCommand())->toBe([$pathComposer]);

        putenv('FORMAL_COMPOSER=' . $phar);
        expect(Tools::composerCommand())->toBe([PHP_BINARY, $phar]);
    } finally {
        foreach ([
            'FORMAL_COMPOSER' => $originalFormal,
            'COMPOSER_BINARY' => $originalComposerBinary,
            'PATH' => $originalPath,
        ] as $name => $value) {
            if (is_string($value) && $value !== '') {
                putenv($name . '=' . $value);
            } else {
                putenv($name);
            }
        }
    }
});

it('resolves Composer for fixtures and avoids built-in development paths', function (): void {
    $root = Tools::root();

    foreach ([
        'fixtures/manual/validate.php',
        'fixtures/release-1.0/validate.php',
        'fixtures/release-candidate/validate.php',
    ] as $file) {
        $contents = (string) file_get_contents($root . '/' . $file);
        expect($contents)->toContain("getenv('FORMAL_COMPOSER')")
            ->toContain("getenv('COMPOSER_BINARY')")
            ->toContain("foreach (['composer', 'composer.phar'] as \$candidate)");
    }
});
