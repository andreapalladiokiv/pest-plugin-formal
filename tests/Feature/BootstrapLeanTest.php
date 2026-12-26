<?php

declare(strict_types=1);

use Pest\Formal\Tests\Support\Tools;

uses()->group('lean');

it('pins the Lean toolchain and builds the minimal smoke theorem', function (): void {
    $root = Tools::root();

    expect(trim((string) file_get_contents($root . '/lean-toolchain')))->toBe('leanprover/lean4:v4.37.1');

    $build = Tools::run(['lake', 'build', 'Formal'], $root, 300);
    expect($build->getExitCode())->toBe(0, $build->getOutput() . $build->getErrorOutput());

    $checkDirectory = Tools::buildDirectory('lean-smoke');
    $checkFile = $checkDirectory . '/SmokeCheck.lean';
    copy($root . '/tests/Fixtures/lean/SmokeCheck.lean', $checkFile);

    $check = Tools::run(['lake', 'env', 'lean', $checkFile], $root, 120);
    $output = $check->getOutput() . $check->getErrorOutput();

    expect($check->getExitCode())->toBe(0, $output);
    expect($output)->toContain('Formal.smoke');
    expect($output)->toContain('2 + 2 = 4');
});
