<?php

declare(strict_types=1);

use Pest\Formal\Tests\Support\Tools;

it('keeps CI jobs, toolchain assertions, Z3 and package validation steps wired to real files', function (): void {
    $root = Tools::root();
    $workflow = (string) file_get_contents($root . '/.github/workflows/ci.yml');
    $composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($composer['require-dev'])->toHaveKey('laravel/pint');
    expect($composer['scripts'] ?? [])->toHaveKeys(['format', 'lint']);
    expect((string) file_get_contents($root . '/pint.json'))->toContain('"preset": "per"');

    expect($workflow)->toContain("on:\n  push:\n  pull_request:\n")
        ->not->toContain('  release-1.0:')
        ->not->toMatch('/^    if:/m');

    foreach ([
        'workflow-lint:',
        'php-and-lean:',
        'self-verification-independent:',
        'clean-consumer:',
        'quickstart-fixtures:',
        'refund-conformance:',
        'refund-history-example:',
        'integer-differential:',
        'domain-contracts:',
        'examples:',
        'compatibility-matrix:',
        'compatibility-pest-5-5:',
        'release-1-0:',
        'release-candidate:',
    ] as $job) {
        expect($workflow)->toContain('  ' . $job);
    }

    foreach ([
        'composer validate --strict --no-interaction',
        'composer lint',
        'composer test:unit',
        'composer validate:manual',
        'php scripts/check-toolchain.php',
        '--project=fixtures/consumer',
        '--project=fixtures/quickstart/green',
        'z3-4.13.4-x64-glibc-2.35.zip',
        'FORMAL_Z3_BINARY',
        'php fixtures/smt/benchmark.php',
        'php fixtures/release-1.0/validate.php',
        'php scripts/verify-examples.php',
        'php scripts/check-toolchain.php --project=examples/ledger',
        'rhysd/actionlint/releases/download/v1.7.7',
        '023070a287cd8cccd71515fedc843f1985bf96c436b7effaecce67290e7e0757',
        '"$RUNNER_TEMP/actionlint-bin/actionlint" .github/workflows/ci.yml',
        "php: ['8.4', '8.5']",
        'Pest 5.4',
        'Pest 5.5',
        'php scripts/check-toolchain.php --pest=5.5',
        'Lean v4.37.1',
    ] as $required) {
        expect($workflow)->toContain($required);
    }

    preg_match_all('/\bphp\s+([A-Za-z0-9_.\/-]+\.php)/', $workflow, $matches);

    foreach (array_unique($matches[1]) as $path) {
        if (! str_contains($path, '/')) {
            continue;
        }

        expect(is_file($root . '/' . $path))->toBeTrue("Workflow references missing PHP file: {$path}");
    }

    preg_match_all('/(?:^|\n)[ \t]*composer\s+([a-z][a-z0-9:_-]*)/', $workflow, $matches);
    $builtins = ['install', 'require', 'update', 'validate'];

    foreach (array_unique($matches[1]) as $command) {
        if (in_array($command, $builtins, true)) {
            continue;
        }

        expect(array_key_exists($command, $composer['scripts'] ?? []))
            ->toBeTrue("Workflow references undefined Composer script: {$command}");
    }
});

it('hardens CI permissions, job timeouts, action pins and shared elan installation', function (): void {
    $root = Tools::root();
    $workflow = (string) file_get_contents($root . '/.github/workflows/ci.yml');
    $setupElan = (string) file_get_contents($root . '/.github/actions/setup-elan/action.yml');

    expect($workflow)->toMatch('/^permissions:\n  contents: read\n/m');

    $jobBlocks = [];
    preg_match_all('/^  ([a-z0-9-]+):\n((?:    .*\n|\n)*?)(?=^  [a-z0-9-]+:|\z)/m', $workflow, $jobMatches, PREG_SET_ORDER);

    foreach ($jobMatches as $match) {
        if ($match[1] === 'workflow-lint' || str_contains($match[2], "\n    steps:\n")) {
            $jobBlocks[$match[1]] = $match[2];
        }
    }

    expect(array_keys($jobBlocks))->toContain(
        'workflow-lint',
        'php-and-lean',
        'static-analysis',
        'self-verification-independent',
        'clean-consumer',
        'quickstart-fixtures',
        'refund-conformance',
        'refund-history-example',
        'integer-differential',
        'domain-contracts',
        'examples',
        'compatibility-matrix',
        'compatibility-pest-5-5',
        'release-1-0',
        'release-candidate',
    );

    foreach ($jobBlocks as $job => $block) {
        expect(preg_match('/^    timeout-minutes: (\d+)$/m', $block, $timeoutMatch))->toBe(1, "Job {$job} must set timeout-minutes");
        expect((int) $timeoutMatch[1])->toBeGreaterThanOrEqual(5, "Job {$job} timeout is too short")
            ->toBeLessThanOrEqual(60, "Job {$job} timeout is too long");
    }

    preg_match_all('/^[ \t]*uses:[ \t]*([^ \t#\n]+)([ \t]*#[^\n]*)?$/m', $workflow, $usesMatches, PREG_SET_ORDER);
    $remoteActions = [];

    foreach ($usesMatches as $match) {
        $reference = $match[1];

        if (str_starts_with($reference, './')) {
            expect(is_file($root . '/' . substr($reference, 2) . '/action.yml'))->toBeTrue("Missing local action {$reference}");

            continue;
        }

        expect($reference)->toMatch('/^[^@]+@[0-9a-f]{40}$/', "Action {$reference} must be pinned to a full commit SHA");
        expect($match[2] ?? '')->toMatch('/#\s*v\d/', "Pinned action {$reference} must document its version in a comment");
        $remoteActions[$reference] = true;
    }

    expect(array_keys($remoteActions))->toEqualCanonicalizing([
        'actions/checkout@11d5960a326750d5838078e36cf38b85af677262',
        'shivammathur/setup-php@c91f2a269170e088f7ac26baf75b2ed61772ce8a',
    ]);

    expect($workflow)->toContain('uses: actions/checkout@11d5960a326750d5838078e36cf38b85af677262 # v4.4.0')
        ->toContain('uses: shivammathur/setup-php@c91f2a269170e088f7ac26baf75b2ed61772ce8a # v2')
        ->toContain('uses: ./.github/actions/setup-elan');

    $leanJobs = [
        'php-and-lean',
        'self-verification-independent',
        'quickstart-fixtures',
        'refund-conformance',
        'examples',
        'compatibility-matrix',
        'compatibility-pest-5-5',
        'release-1-0',
        'release-candidate',
    ];

    foreach ($jobBlocks as $job => $block) {
        if (in_array($job, $leanJobs, true)) {
            expect(substr_count($block, 'uses: ./.github/actions/setup-elan'))->toBe(1, "Lean job {$job} must use the shared setup-elan action");
        } else {
            expect($block)->not->toContain('uses: ./.github/actions/setup-elan', "Non-Lean job {$job} must not install Lean");
        }
    }

    expect(substr_count($workflow, 'uses: ./.github/actions/setup-elan'))->toBe(count($leanJobs));
    expect($workflow)->not->toContain('elan-init.sh')
        ->not->toContain('elan.lean-lang.org');

    expect(preg_match('/curl[^\n]*\|\s*(?:sh|bash)\b/', $workflow))->toBe(0);
    expect(preg_match('/curl[^\n]*\|\s*(?:sh|bash)\b/', $setupElan))->toBe(0);

    expect($setupElan)->toContain('using: composite')
        ->toContain('https://github.com/leanprover/elan/releases/download/v4.5.0/elan-x86_64-unknown-linux-gnu.tar.gz')
        ->toContain('797beeb1244d07a6887942f85b32b5c03339c5a69adbb24ffa6ca747eb6bd5e4')
        ->toContain('sha256sum -c -')
        ->toContain('--default-toolchain none --no-modify-path')
        ->toContain('echo "$HOME/.elan/bin" >> "$GITHUB_PATH"')
        ->toContain('toolchain="$(tr -d \'\r\n\' < lean-toolchain)"')
        ->toContain('test "$toolchain" = "leanprover/lean4:v4.37.1"')
        ->toContain('"$HOME/.elan/bin/elan" toolchain install "$toolchain"')
        ->toContain('"$HOME/.elan/bin/lean" --version');
});

it('keeps required branch protection checks in sync with workflow job names', function (): void {
    $root = Tools::root();
    $workflow = (string) file_get_contents($root . '/.github/workflows/ci.yml');
    $branchProtection = (string) file_get_contents($root . '/scripts/configure-main-branch-protection.sh');

    expect($workflow)->toContain("php: ['8.4', '8.5']");

    preg_match_all('/^  [a-z0-9-]+:\n(?:.*\n)*?    name: ([^\n]+)$/m', $workflow, $nameMatches);
    $workflowChecks = [];

    foreach ($nameMatches[1] as $name) {
        if (str_contains($name, '${{ matrix.php }}')) {
            foreach (['8.4', '8.5'] as $php) {
                $workflowChecks[] = str_replace('${{ matrix.php }}', $php, $name);
            }

            continue;
        }

        $workflowChecks[] = $name;
    }

    preg_match('/"contexts": \[(.*?)\]/s', $branchProtection, $contextsMatch);
    preg_match_all('/^\s*"([^"]+)",?$/m', $contextsMatch[1] ?? '', $contextMatches);
    $protectedChecks = $contextMatches[1];

    expect($workflowChecks)->not->toBeEmpty()
        ->toEqualCanonicalizing($protectedChecks);
});
