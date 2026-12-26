<?php

declare(strict_types=1);

use Pest\Formal\Cache\ArtifactCache;
use Pest\Formal\Tests\Support\Tools;

it('freezes candidate metadata, documents stability and outstanding release blockers', function (): void {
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
    expect($composer['require']['php'])->toBe('^8.4');
    expect($composer['require']['pestphp/pest'])->toBe('^5.4');
    expect($composer['extra']['pest']['plugins'])->toContain(\Pest\Formal\Plugin::class);
    expect($composer['bin'])->toContain('bin/pest-formal');

    $stability = (string) file_get_contents($root . '/docs/api-stability.md');
    expect($stability)->toContain('## Classification');
    expect($stability)->toContain('| Pest DSL | **Stable** |');
    expect($stability)->toContain('| Reports and CLI | **Stable** |');
    expect($stability)->toContain('| PHPStan integration | **Stable, optional** |');
    expect($stability)->toContain('| Z3 backend | **Experimental** |');
    expect($stability)->toContain('| Source extraction / translation boundary | **Experimental** |');
    expect($stability)->toContain('## Deferred (not in 1.0)');
    expect($stability)->toContain('Automatic PHP source translation');
    expect($stability)->toContain('Packagist publication');
    expect($stability)->toContain('ADR 0001');

    $candidate = (string) file_get_contents($root . '/docs/release-candidate.md');
    expect($candidate)->toContain('Candidate version: **1.0.0-RC.1**');
    expect($candidate)->toContain('## Validate this candidate');
    expect($candidate)->toContain('## Upgrade steps from 0.x development snapshots');
    expect($candidate)->toContain('## Outstanding release blockers checklist');
    expect($candidate)->toContain('#31 / #34');
    expect($candidate)->toContain('#32');
    expect($candidate)->toContain('#33');
    expect($candidate)->toContain('Packagist');
    expect($candidate)->toContain('no-go');
    expect($candidate)->toContain($canonicalRepository)
        ->toContain('main')
        ->toContain('closed prematurely')
        ->toContain('needs reopening')
        ->not->toContain('agent/pest-formal-1.0')
        ->not->toContain('Sanchous98/pest-plugin-formal');

    $changelog = (string) file_get_contents($root . '/CHANGELOG.md');
    expect($changelog)->toContain('## [1.0.0-RC.1]');
    expect($changelog)->toContain('Deferred / Known limitations');
    expect($changelog)->toContain('Automatic PHP source translation is **no-go**');
});

it('marks stable public API entry points with @api and keeps cache internals internal', function (): void {
    $stableClasses = [
        \Pest\Formal\Plugin::class,
        \Pest\Formal\Proof\PendingProof::class,
        \Pest\Formal\Proof\ProofDefinition::class,
        \Pest\Formal\Dsl\PropertySpecification::class,
        \Pest\Formal\Expression\VariableBinding::class,
        \Pest\Formal\Lean\LeanProject::class,
        \Pest\Formal\Lean\LeanRunner::class,
        \Pest\Formal\Verification\TheoremVerifier::class,
        \Pest\Formal\Verification\AxiomPolicy::class,
        \Pest\Formal\Property\PropertyVerifier::class,
        \Pest\Formal\Report\VerificationReport::class,
        \Pest\Formal\Report\VerificationReportRunner::class,
        \Pest\Formal\Report\ContractEvidenceReporter::class,
        \Pest\Formal\Witness\Witness::class,
        \Pest\Formal\Counterexample\CounterexampleReplay::class,
        \Pest\Formal\Conformance\RefundImplementation::class,
        \Pest\Formal\Refund\RefundMachine::class,
        \Pest\Formal\Stateful\StatefulSpecification::class,
        \Pest\Formal\Arithmetic\ArithmeticSafetyVerifier::class,
        \Pest\Formal\Domain\ValueObjectMapping::class,
        \Pest\Formal\Report\ReportExitCode::class,
        \Pest\Formal\Integration\PHPStan\DomainContractRule::class,
        \Pest\Formal\Source\PhpTargetPlatform::class,
        \Pest\Formal\Contract\ConflictingContractDeclaration::class,
        \Pest\Formal\Contract\ContractCheckDefinition::class,
        \Pest\Formal\Contract\ContractChecker::class,
        \Pest\Formal\Contract\ContractCheckRefused::class,
        \Pest\Formal\Contract\ContractCheckResult::class,
        \Pest\Formal\Contract\ContractInputGenerator::class,
        \Pest\Formal\Contract\ContractClause::class,
        \Pest\Formal\Contract\ContractClauseKind::class,
        \Pest\Formal\Contract\ContractExpressionParser::class,
        \Pest\Formal\Contract\ContractParameter::class,
        \Pest\Formal\Contract\ContractRegistry::class,
        \Pest\Formal\Contract\ContractResult::class,
        \Pest\Formal\Contract\ContractSource::class,
        \Pest\Formal\Contract\Ensures::class,
        \Pest\Formal\Contract\MethodContract::class,
        \Pest\Formal\Contract\MethodContractDiscovery::class,
        \Pest\Formal\Contract\PendingContract::class,
        \Pest\Formal\Contract\PendingContractCheck::class,
        \Pest\Formal\Contract\Requires::class,
    ];

    foreach ($stableClasses as $class) {
        $reflection = new ReflectionClass($class);
        $doc = $reflection->getDocComment();
        expect(is_string($doc) && str_contains($doc, '@api'))->toBeTrue("Missing @api on {$class}");
    }

    foreach (['prove', 'integer', 'boolean', 'finiteEnum', 'contract', 'checkContract', 'domainContract', 'conform', 'counterexample'] as $function) {
        $reflection = new ReflectionFunction('Pest\\Formal\\' . $function);
        $doc = $reflection->getDocComment();
        expect(is_string($doc) && str_contains($doc, '@api'))->toBeTrue("Missing @api on function {$function}");
    }

    expect((new ReflectionClass(ArtifactCache::class))->getDocComment())->toContain('@internal');
    expect((new ReflectionClass(\Pest\Formal\Smt\Z3Solver::class))->getDocComment() ?? '')->not->toContain('@api');
    $propertyProof = (new ReflectionMethod(\Pest\Formal\Report\ContractEvidenceReporter::class, 'propertyProof'))->getDocComment();
    expect(is_string($propertyProof) && str_contains($propertyProof, '@internal'))->toBeTrue();
    expect($propertyProof)->not->toContain('@api');
});

it('installs the current 1.0.0 candidate into fresh Composer projects and runs quickstart plus failing example', function (): void {
    $workDirectory = Tools::root() . '/build/tests/release-candidate';
    $process = Tools::run([
        PHP_BINARY,
        Tools::root() . '/fixtures/release-candidate/validate.php',
        '--work-dir=' . $workDirectory,
    ], Tools::root(), 300);
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);
    expect($output)->toContain('Release candidate 1.0.0 validated in fresh Composer projects.');
    expect($output)->toContain('Quickstart: normal, filtered, parallel and CLI report passed.');
    expect($output)->toContain('Failing example: non-zero exit with expected Lean diagnostics.');
    expect($output)->toContain('Package metadata: canonical repository andreapalladiokiv/pest-plugin-formal (main); Composer vendor sanchous98/pest-plugin-formal.');
    expect($output)->toContain('Tag/publication remain BLOCKED; issue #33 was closed prematurely and needs reopening.');
    expect(is_file($workDirectory . '/quickstart/vendor/bin/pest-formal'))->toBeTrue();
    expect(is_file($workDirectory . '/failing/vendor/bin/pest'))->toBeTrue();
})->group('lean');
