<?php

declare(strict_types=1);

use Pest\Formal\Cache\ProofVerificationCache;
use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Lean\DeclarationInspection;
use Pest\Formal\Lean\DeclarationKind;
use Pest\Formal\Lean\Diagnostic;
use Pest\Formal\Lean\DiagnosticSeverity;
use Pest\Formal\Lean\SourceLocation;
use Pest\Formal\Report\CheckDefinition;
use Pest\Formal\Report\CheckKind;
use Pest\Formal\Report\CheckManifest;
use Pest\Formal\Report\ContractEvidence;
use Pest\Formal\Report\ContractEvidenceKind;
use Pest\Formal\Report\ReportCheck;
use Pest\Formal\Report\ReportEvidenceKind;
use Pest\Formal\Report\ReportExitCode;
use Pest\Formal\Report\ReportLocation;
use Pest\Formal\Report\ReplayHint;
use Pest\Formal\Report\VerificationReport;
use Pest\Formal\Report\VerificationReportRunner;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\VerificationOutcomeStatus;
use Pest\Formal\Verification\VerificationResult;
use Pest\Formal\Verification\VerificationStatus;

require_once __DIR__ . '/../../fixtures/contracts/ContractMethods.php';

it('builds a versioned JSON report with evidence kind, locations, diagnostics and replay hints', function (): void {
    $result = new VerificationResult(
        status: VerificationStatus::ElaborationFailed,
        module: 'Broken',
        declaration: 'Broken.failed',
        expectedProposition: '2 + 2 = 5',
        diagnostics: [
            new Diagnostic(
                DiagnosticSeverity::Error,
                new SourceLocation('/project/Broken.lean', 4, 2),
                'unsolved goals',
                'Broken.lean:4:2: error: unsolved goals',
            ),
        ],
        message: 'Lean build failed for module Broken.',
    );
    $replay = new ReplayHint('vendor/bin/pest-formal verify --manifest=checks.json --filter=broken', 'Re-run after fixing the proof.');
    $check = ReportCheck::fromVerificationResult($result, 'broken', 'Broken.failed', true, ReportEvidenceKind::LeanProof, $replay);

    expect($check->passed)->toBeFalse();
    expect($check->status)->toBe('elaboration_failed');
    expect($check->evidenceKind)->toBe(ReportEvidenceKind::LeanProof);
    expect($check->locations)->toHaveCount(1);
    expect($check->locations[0]->format())->toBe('/project/Broken.lean:4:2');
    expect($check->diagnostics)->toHaveCount(1);
    expect($check->diagnostics[0]->message)->toBe('unsolved goals');
    expect($check->replay?->command)->toContain('--filter=broken');

    $report = VerificationReport::fromChecks([$check], ['manifest' => 'checks.json']);
    $array = $report->toArray();

    expect($array['schema'])->toBe('pest-formal-report');
    expect($array['version'])->toBe(1);
    expect($array['status'])->toBe('failed');
    expect($array['exitCode'])->toBe(1);
    expect($array['summary']['total'])->toBe(1);
    expect($array['summary']['requiredFailed'])->toBe(1);
    expect($array['checks'][0]['evidenceKind'])->toBe('lean_proof');
    expect($array['checks'][0]['locations'][0]['file'])->toBe('/project/Broken.lean');
    expect($array['checks'][0]['diagnostics'][0]['severity'])->toBe('error');
    expect($array['checks'][0]['replay']['command'])->toContain('--filter=broken');
    expect($array['checks'][0]['replay']['hint'])->toBe('Re-run after fixing the proof.');

    $json = $report->toJson();
    $decoded = VerificationReport::fromJson($json);
    expect($decoded->toArray())->toBe($array);
    expect($decoded->exitCode)->toBe(ReportExitCode::VerificationFailed);
    expect(fn() => VerificationReport::fromJson('{"schema":"pest-formal-report","version":2}'))
        ->toThrow(InvalidArgumentException::class, 'Unsupported report version');
});

it('normalizes associative evidence collections to lists in reports and cache payloads', function (): void {
    $inspection = new DeclarationInspection(
        name: 'Demo.cap',
        kind: DeclarationKind::Theorem,
        proposition: 'True',
        axioms: [4 => 'propext', 9 => 'Classical.choice'],
        statementMatches: true,
    );
    $diagnostic = new Diagnostic(
        DiagnosticSeverity::Error,
        new SourceLocation('/project/Demo.lean', 2, 1),
        'disallowed axiom',
        'Demo.lean:2:1: error: disallowed axiom',
    );
    $result = new VerificationResult(
        status: VerificationStatus::DisallowedAxiom,
        module: 'Demo',
        declaration: 'Demo.cap',
        expectedProposition: 'True',
        inspection: $inspection,
        diagnostics: [5 => $diagnostic],
        disallowedAxioms: [7 => 'sorryAx'],
        message: 'Disallowed axiom used.',
    );

    expect($inspection->axioms)->toBe(['propext', 'Classical.choice']);
    expect($result->diagnostics)->toBe([$diagnostic]);
    expect($result->disallowedAxioms)->toBe(['sorryAx']);

    $check = ReportCheck::fromVerificationResult($result, 'demo', 'Demo.cap', true);
    $serialized = $check->toArray();
    expect($serialized['details']['inspection']['axioms'])->toBe(['propext', 'Classical.choice']);
    expect($serialized['details']['disallowedAxioms'])->toBe(['sorryAx']);
    expect(json_encode($serialized, JSON_THROW_ON_ERROR))
        ->toContain('"axioms":[')
        ->not->toContain('"axioms":{"')
        ->toContain('"disallowedAxioms":[')
        ->not->toContain('"disallowedAxioms":{"');

    $directCheck = new ReportCheck(
        id: 'direct',
        name: 'Direct check',
        required: true,
        status: 'disallowed_axiom',
        evidenceKind: ReportEvidenceKind::LeanProof,
        passed: false,
        locations: [3 => new ReportLocation('/project/Demo.lean', 2, 1)],
        diagnostics: [8 => \Pest\Formal\Report\ReportDiagnostic::fromLeanDiagnostic($diagnostic)],
    );
    expect($directCheck->locations)->toHaveCount(1);
    expect($directCheck->diagnostics)->toHaveCount(1);
    expect(json_encode($directCheck->toArray(), JSON_THROW_ON_ERROR))
        ->toContain('"locations":[')
        ->toContain('"diagnostics":[');

    $encoded = ProofVerificationCache::encodeResult($result);
    expect($encoded['inspection'])->toBeArray();
    expect($encoded['inspection']['axioms'])->toBe(['propext', 'Classical.choice']);
    expect($encoded['diagnostics'])->toBeArray();
    expect($encoded['diagnostics'])->toHaveCount(1);
    expect($encoded['disallowedAxioms'])->toBe(['sorryAx']);
    expect(json_encode($encoded, JSON_THROW_ON_ERROR))
        ->toContain('"axioms":[')
        ->not->toContain('"axioms":{"')
        ->toContain('"diagnostics":[')
        ->toContain('"disallowedAxioms":[');

    $decoded = ProofVerificationCache::decodeResult($encoded);
    expect($decoded)->not->toBeNull();
    expect($decoded?->inspection?->axioms)->toBe(['propext', 'Classical.choice']);
    expect($decoded?->diagnostics)->toHaveCount(1);
    expect($decoded?->disallowedAxioms)->toBe(['sorryAx']);

    $contract = (new MethodContractDiscovery())->discover(\PestFormalFixture\Contracts\SubtractionAttributes::class, 'sub');
    $evidence = new ContractEvidence(
        kind: ContractEvidenceKind::SampledPhpCheck,
        status: VerificationOutcomeStatus::Refuted,
        contract: $contract,
        assumptions: [6 => 'a >= b'],
        summary: 'sample mismatch',
    );
    expect($evidence->assumptions)->toBe(['a >= b']);
    expect($evidence->toArray()['assumptions'])->toBe(['a >= b']);
    $evidenceCheck = ReportCheck::fromContractEvidence($evidence, 'sample', 'subtraction sample', true);
    expect($evidenceCheck->toArray()['details']['assumptions'])->toBe(['a >= b']);
});

it('separates required and optional failures and documents empty and error exit codes', function (): void {
    $pass = new ReportCheck('pass', 'passing proof', true, 'verified', ReportEvidenceKind::LeanProof, true);
    $optionalFail = new ReportCheck('optional', 'optional proof', false, 'declaration_not_found', ReportEvidenceKind::LeanProof, false);
    $requiredFail = new ReportCheck('required', 'required proof', true, 'timeout', ReportEvidenceKind::LeanProof, false);

    $optionalOnly = VerificationReport::fromChecks([$pass, $optionalFail]);
    expect($optionalOnly->exitCode)->toBe(ReportExitCode::Success);
    expect($optionalOnly->exitCode->value)->toBe(0);
    expect($optionalOnly->summary()['requiredFailed'])->toBe(0);
    expect($optionalOnly->summary()['optionalFailed'])->toBe(1);
    expect($optionalOnly->summary()['passed'])->toBe(1);
    expect($optionalOnly->summary()['failed'])->toBe(1);

    $required = VerificationReport::fromChecks([$pass, $requiredFail]);
    expect($required->exitCode)->toBe(ReportExitCode::VerificationFailed);
    expect($required->exitCode->value)->toBe(1);
    expect($required->summary()['requiredFailed'])->toBe(1);

    $empty = VerificationReport::fromChecks([]);
    expect($empty->exitCode)->toBe(ReportExitCode::EmptySelection);
    expect($empty->exitCode->value)->toBe(3);
    expect($empty->toArray()['status'])->toBe('empty');
    expect($empty->error)->toContain('matched no checks');

    $error = VerificationReport::error('bad manifest', ['manifest' => 'missing.json']);
    expect($error->exitCode)->toBe(ReportExitCode::UsageError);
    expect($error->exitCode->value)->toBe(2);
    expect($error->toArray()['status'])->toBe('error');
    expect($error->error)->toBe('bad manifest');
});

it('reports contract evidence as a distinct non-proof evidence kind with source locations', function (): void {
    $contract = (new MethodContractDiscovery())->discover(\PestFormalFixture\Contracts\SubtractionAttributes::class, 'sub');
    $evidence = new ContractEvidence(
        kind: ContractEvidenceKind::SampledPhpCheck,
        status: VerificationOutcomeStatus::Refuted,
        contract: $contract,
        assumptions: ['a >= b'],
        summary: 'sample mismatch',
        failureLocation: $contract->source->span,
    );
    $check = ReportCheck::fromContractEvidence($evidence, 'sample', 'subtraction sample', true);
    $array = $check->toArray();

    expect($check->passed)->toBeFalse();
    expect($check->evidenceKind)->toBe(ReportEvidenceKind::SampledPhpCheck);
    expect($array['evidenceKind'])->toBe('sampled_php_check');
    expect($array['locations'][0]['file'])->toBe($contract->source->file);
    expect($array['details']['method'])->toBe(\PestFormalFixture\Contracts\SubtractionAttributes::class . '::sub');
    expect($array['details']['experimental'])->toBeFalse();
});

it('serializes and parses specification_consistent contract model evidence as non-passing', function (): void {
    $contract = (new MethodContractDiscovery())->discover(\PestFormalFixture\Contracts\ProvableSubtractionContract::class, 'sub');
    $evidence = new ContractEvidence(
        kind: ContractEvidenceKind::ModelProof,
        status: VerificationOutcomeStatus::SpecificationConsistent,
        contract: $contract,
        assumptions: ['(0 <= $b)'],
        summary: 'Contract specification consistency only; not evidence about the PHP method body.',
        failureLocation: $contract->source->span,
        details: [
            'claim' => 'specification_consistency',
            'methodVerified' => false,
            'resultConstrained' => false,
            'resultModel' => 'unsupported',
        ],
    );

    expect($evidence->isSuccessful())->toBeFalse();

    $check = ReportCheck::fromContractEvidence($evidence, 'contract', 'contract specification', true);
    expect($check->status)->toBe('specification_consistent');
    expect($check->passed)->toBeFalse();

    $report = VerificationReport::fromChecks([$check]);
    expect($report->exitCode->value)->toBe(1);
    expect($report->toArray()['checks'][0]['status'])->toBe('specification_consistent');
    expect($report->toArray()['checks'][0]['passed'])->toBeFalse();
    expect($report->toArray()['checks'][0]['details']['evidence']['details']['claim'])->toBe('specification_consistency');

    $roundTrip = VerificationReport::fromJson($report->toJson());
    expect($roundTrip->toArray())->toBe($report->toArray());
});

it('rejects a forged passing specification_consistent report check', function (): void {
    $report = VerificationReport::fromChecks([
        new ReportCheck('contract', 'contract specification', true, 'specification_consistent', ReportEvidenceKind::ModelProof, false),
    ])->toArray();
    $report['checks'][0]['passed'] = true;
    $report['exitCode'] = 0;
    $report['status'] = 'passed';
    $report['summary'] = [
        'total' => 1,
        'passed' => 1,
        'failed' => 0,
        'requiredTotal' => 1,
        'requiredPassed' => 1,
        'requiredFailed' => 0,
        'optionalTotal' => 0,
        'optionalPassed' => 0,
        'optionalFailed' => 0,
    ];

    expect(fn() => VerificationReport::fromArray($report))
        ->toThrow(InvalidArgumentException::class, 'Report check is malformed or inconsistent');
});

it('parses versioned check manifests and rejects malformed manifests with clear errors', function (): void {
    $base = Tools::buildDirectory('report-manifest');
    $project = Tools::root() . '/tests/Fixtures/lean-runner/verify';
    $spec = Tools::root() . '/tests/Fixtures/report/property.php';
    $valid = [
        'schema' => 'pest-formal-checks',
        'version' => 1,
        'checks' => [
            [
                'id' => 'complete',
                'name' => 'Verification complete',
                'required' => true,
                'kind' => 'theorem',
                'project' => $project,
                'module' => 'VerificationCases',
                'declaration' => 'VerificationCases.complete',
                'expect' => '2 + 2 = 4',
                'timeout' => 120,
            ],
            [
                'id' => 'property',
                'required' => false,
                'kind' => 'property',
                'spec' => $spec,
                'timeout' => 30,
            ],
        ],
    ];
    $manifestPath = $base . '/checks.json';
    file_put_contents($manifestPath, json_encode($valid, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    $manifest = CheckManifest::loadFile($manifestPath);

    expect($manifest->checks)->toHaveCount(2);
    expect($manifest->checks[0]->kind)->toBe(CheckKind::Theorem);
    expect($manifest->checks[0]->required)->toBeTrue();
    expect($manifest->checks[0]->timeoutSeconds)->toBe(120.0);
    expect($manifest->checks[0]->replayCommand)->toContain('--manifest=')->toContain('--filter=');
    expect($manifest->checks[1]->kind)->toBe(CheckKind::Property);
    expect($manifest->checks[1]->required)->toBeFalse();
    expect($manifest->checks[1]->specPath)->toBe($spec);

    $invalidSchemas = [
        ['schema' => 'wrong', 'version' => 1, 'checks' => []],
        ['schema' => 'pest-formal-checks', 'version' => 2, 'checks' => []],
        ['schema' => 'pest-formal-checks', 'version' => 1, 'checks' => [['id' => 'x', 'project' => $project]]],
        ['schema' => 'pest-formal-checks', 'version' => 1, 'checks' => [
            ['id' => 'x', 'project' => $project, 'module' => 'VerificationCases', 'declaration' => 'a'],
            ['id' => 'x', 'project' => $project, 'module' => 'VerificationCases', 'declaration' => 'b'],
        ]],
        ['schema' => 'pest-formal-checks', 'version' => 1, 'checks' => [
            ['id' => 'x', 'project' => $project, 'module' => 'VerificationCases', 'declaration' => 'a', 'timeout' => 0],
        ]],
        ['schema' => 'pest-formal-checks', 'version' => 1, 'checks' => [
            ['id' => 'x', 'kind' => 'unknown'],
        ]],
    ];

    foreach ($invalidSchemas as $invalid) {
        expect(fn() => CheckManifest::fromJson(json_encode($invalid, JSON_THROW_ON_ERROR), $base))
            ->toThrow(InvalidArgumentException::class);
    }

    expect(fn() => CheckManifest::loadFile($base . '/missing.json'))->toThrow(InvalidArgumentException::class, 'not found');
});

it('runs checks through the runner API and records optional failures without failing the report', function (): void {
    $runner = new VerificationReportRunner(cacheEnabled: false);
    $project = Tools::root() . '/tests/Fixtures/lean-runner/verify';
    $missingTool = new CheckDefinition(
        id: 'missing-tool',
        name: 'missing lake',
        required: false,
        kind: CheckKind::Theorem,
        projectDirectory: $project,
        module: 'VerificationCases',
        declaration: 'VerificationCases.complete',
        lakeBinary: '/nonexistent/lake',
    );
    $requiredMissing = new CheckDefinition(
        id: 'required-missing',
        name: 'required missing lake',
        required: true,
        kind: CheckKind::Theorem,
        projectDirectory: $project,
        module: 'VerificationCases',
        declaration: 'VerificationCases.complete',
        lakeBinary: '/nonexistent/lake',
    );

    $optional = $runner->run([$missingTool], selection: ['mode' => 'optional-test']);
    expect($optional->exitCode)->toBe(ReportExitCode::Success);
    expect($optional->checks[0]->status)->toBe('missing_toolchain');
    expect($optional->checks[0]->required)->toBeFalse();
    expect($optional->checks[0]->replay)->not->toBeNull();

    $required = $runner->run([$requiredMissing]);
    expect($required->exitCode)->toBe(ReportExitCode::VerificationFailed);
    expect($required->checks[0]->status)->toBe('missing_toolchain');
    expect($required->checks[0]->message)->toContain('not found');

    $empty = $runner->run([$missingTool], static fn(CheckDefinition $check): bool => $check->id === 'no-match');
    expect($empty->exitCode)->toBe(ReportExitCode::EmptySelection);
    expect($empty->checks)->toBe([]);
});

function reportCheckPayload(
    string $evidenceKind,
    string $status,
    bool $passed,
    array $details = [],
): array {
    return [
        'id' => 'check',
        'name' => 'check',
        'required' => true,
        'status' => $status,
        'passed' => $passed,
        'evidenceKind' => $evidenceKind,
        'locations' => [],
        'diagnostics' => [],
        'replay' => null,
        'message' => null,
        'details' => $details,
    ];
}

function sampledEvidenceDetails(int $checked, int $passed, int $failed, int $skipped = 0): array
{
    return [
        'evidence' => [
            'details' => [
                'checkedSamples' => $checked,
                'passedSamples' => $passed,
                'failedSamples' => $failed,
                'skippedSamples' => $skipped,
            ],
        ],
    ];
}

it('enforces allowed statuses and counter semantics for every evidence kind', function (): void {
    $valid = [
        [ReportEvidenceKind::LeanProof->value, 'verified', true, []],
        [ReportEvidenceKind::LeanProof->value, 'timeout', false, []],
        [ReportEvidenceKind::ModelProof->value, 'verified', true, []],
        [ReportEvidenceKind::ModelProof->value, 'proven', true, []],
        [ReportEvidenceKind::ModelProof->value, 'specification_consistent', false, []],
        [ReportEvidenceKind::ModelProof->value, 'unknown', false, []],
        [ReportEvidenceKind::TranslatedObligation->value, 'unsupported', false, []],
        [ReportEvidenceKind::TranslatedObligation->value, 'proven', true, []],
        [ReportEvidenceKind::SampledPhpCheck->value, 'unknown', true, sampledEvidenceDetails(2, 2, 0)],
        [ReportEvidenceKind::SampledPhpCheck->value, 'unknown', false, sampledEvidenceDetails(0, 0, 0)],
        [ReportEvidenceKind::SampledPhpCheck->value, 'refuted', false, sampledEvidenceDetails(2, 1, 1)],
        [ReportEvidenceKind::SampledPhpCheck->value, 'unsupported', false, []],
        [ReportEvidenceKind::Counterexample->value, 'refuted', false, []],
        [ReportEvidenceKind::Counterexample->value, 'unknown', false, []],
        [ReportEvidenceKind::Conformance->value, 'unknown', false, []],
        [ReportEvidenceKind::DomainContract->value, 'invalid_specification', false, []],
    ];

    foreach ($valid as [$kind, $status, $passed, $details]) {
        $check = ReportCheck::fromArray(reportCheckPayload($kind, $status, $passed, $details));
        expect($check)->not->toBeNull("Expected valid {$kind}/{$status}/" . ($passed ? 'pass' : 'fail'));
    }

    $invalid = [
        [ReportEvidenceKind::LeanProof->value, 'proven', true, []],
        [ReportEvidenceKind::LeanProof->value, 'unknown', false, []],
        [ReportEvidenceKind::LeanProof->value, 'verified', false, []],
        [ReportEvidenceKind::ModelProof->value, 'verified', false, []],
        [ReportEvidenceKind::ModelProof->value, 'specification_consistent', true, []],
        [ReportEvidenceKind::TranslatedObligation->value, 'verified', true, []],
        [ReportEvidenceKind::SampledPhpCheck->value, 'verified', true, []],
        [ReportEvidenceKind::SampledPhpCheck->value, 'proven', true, []],
        [ReportEvidenceKind::SampledPhpCheck->value, 'proof_failed', false, []],
        [ReportEvidenceKind::SampledPhpCheck->value, 'unknown', true, sampledEvidenceDetails(0, 0, 0)],
        [ReportEvidenceKind::SampledPhpCheck->value, 'unknown', false, sampledEvidenceDetails(2, 2, 0)],
        [ReportEvidenceKind::SampledPhpCheck->value, 'unknown', true, sampledEvidenceDetails(2, 1, 1)],
        [ReportEvidenceKind::SampledPhpCheck->value, 'unknown', true, sampledEvidenceDetails(2, 1, 0)],
        [ReportEvidenceKind::SampledPhpCheck->value, 'unknown', true, sampledEvidenceDetails(-1, -1, 0)],
        [ReportEvidenceKind::SampledPhpCheck->value, 'unknown', true, [
            'evidence' => ['details' => ['checkedSamples' => '2', 'passedSamples' => 2, 'failedSamples' => 0, 'skippedSamples' => 0]],
        ]],
        [ReportEvidenceKind::SampledPhpCheck->value, 'refuted', true, sampledEvidenceDetails(2, 1, 1)],
        [ReportEvidenceKind::SampledPhpCheck->value, 'refuted', false, sampledEvidenceDetails(2, 2, 0)],
        [ReportEvidenceKind::Counterexample->value, 'proven', true, []],
        [ReportEvidenceKind::Counterexample->value, 'verified', true, []],
        [ReportEvidenceKind::Counterexample->value, 'refuted', true, []],
        [ReportEvidenceKind::Conformance->value, 'proven', true, []],
        [ReportEvidenceKind::Conformance->value, 'verified', true, []],
        [ReportEvidenceKind::DomainContract->value, 'verified', true, []],
        [ReportEvidenceKind::DomainContract->value, 'proven', true, []],
    ];

    foreach ($invalid as [$kind, $status, $passed, $details]) {
        expect(ReportCheck::fromArray(reportCheckPayload($kind, $status, $passed, $details)))
            ->toBeNull("Expected invalid {$kind}/{$status}/" . ($passed ? 'pass' : 'fail'));
    }
});

it('rejects forged sampled and counterexample proof verdicts in serialized reports', function (string $kind, string $status): void {
    $base = VerificationReport::fromChecks([
        new ReportCheck('check', 'check', true, 'verified', ReportEvidenceKind::LeanProof, true),
    ])->toArray();
    $forged = $base;
    $forged['checks'][0]['evidenceKind'] = $kind;
    $forged['checks'][0]['status'] = $status;
    $forged['checks'][0]['passed'] = true;
    $forged['checks'][0]['details'] = [];

    expect(fn() => VerificationReport::fromArray($forged))
        ->toThrow(InvalidArgumentException::class, 'Report check is malformed or inconsistent');
})->with([
    'sampled verified' => ['sampled_php_check', 'verified'],
    'counterexample proven' => ['counterexample', 'proven'],
]);

it('rejects malicious or inconsistent parsed report fields', function (): void {
    $pass = new ReportCheck('pass', 'passing proof', true, 'verified', ReportEvidenceKind::LeanProof, true);
    $fail = new ReportCheck('fail', 'failing proof', true, 'timeout', ReportEvidenceKind::LeanProof, false);
    $valid = VerificationReport::fromChecks([$pass, $fail], ['manifest' => 'checks.json'])->toArray();

    $inconsistentExit = $valid;
    $inconsistentExit['exitCode'] = 0;
    $inconsistentExit['status'] = 'passed';
    expect(fn() => VerificationReport::fromJson(json_encode($inconsistentExit, JSON_THROW_ON_ERROR)))
        ->toThrow(InvalidArgumentException::class, 'inconsistent with its checks');

    $inconsistentStatus = $valid;
    $inconsistentStatus['status'] = 'passed';
    expect(fn() => VerificationReport::fromJson(json_encode($inconsistentStatus, JSON_THROW_ON_ERROR)))
        ->toThrow(InvalidArgumentException::class, 'status does not match exitCode');

    $inconsistentSummary = $valid;
    $inconsistentSummary['summary']['passed'] = 2;
    expect(fn() => VerificationReport::fromJson(json_encode($inconsistentSummary, JSON_THROW_ON_ERROR)))
        ->toThrow(InvalidArgumentException::class, 'summary is inconsistent');

    $inconsistentSummaryTotal = $valid;
    $inconsistentSummaryTotal['summary']['total'] = 99;
    expect(fn() => VerificationReport::fromJson(json_encode($inconsistentSummaryTotal, JSON_THROW_ON_ERROR)))
        ->toThrow(InvalidArgumentException::class, 'summary is inconsistent');

    $forgedPassed = $valid;
    // Claim a timeout check passed while keeping the aggregate fields
    // internally consistent; only status versus passed is contradictory.
    $forgedPassed['checks'][1]['passed'] = true;
    $forgedPassed['exitCode'] = 0;
    $forgedPassed['status'] = 'passed';
    $forgedPassed['summary'] = [
        'total' => 2,
        'passed' => 2,
        'failed' => 0,
        'requiredTotal' => 2,
        'requiredPassed' => 2,
        'requiredFailed' => 0,
        'optionalTotal' => 0,
        'optionalPassed' => 0,
        'optionalFailed' => 0,
    ];
    expect(fn() => VerificationReport::fromJson(json_encode($forgedPassed, JSON_THROW_ON_ERROR)))
        ->toThrow(InvalidArgumentException::class, 'Report check is malformed or inconsistent');

    $forgedFailed = $valid;
    $forgedFailed['checks'][0]['passed'] = false;
    expect(fn() => VerificationReport::fromJson(json_encode($forgedFailed, JSON_THROW_ON_ERROR)))
        ->toThrow(InvalidArgumentException::class, 'Report check is malformed or inconsistent');

    $unknownStatus = $valid;
    $unknownStatus['checks'][0]['status'] = 'definitely_verified';
    expect(fn() => VerificationReport::fromJson(json_encode($unknownStatus, JSON_THROW_ON_ERROR)))
        ->toThrow(InvalidArgumentException::class, 'Report check is malformed or inconsistent');

    $emptySuccess = $valid;
    $emptySuccess['checks'] = [];
    $emptySuccess['error'] = null;
    $emptySuccess['exitCode'] = 0;
    $emptySuccess['status'] = 'passed';
    $emptySuccess['summary'] = [
        'total' => 0,
        'passed' => 0,
        'failed' => 0,
        'requiredTotal' => 0,
        'requiredPassed' => 0,
        'requiredFailed' => 0,
        'optionalTotal' => 0,
        'optionalPassed' => 0,
        'optionalFailed' => 0,
    ];
    expect(fn() => VerificationReport::fromJson(json_encode($emptySuccess, JSON_THROW_ON_ERROR)))
        ->toThrow(InvalidArgumentException::class, 'Empty report must describe');

    $empty = VerificationReport::fromChecks([]);
    expect(VerificationReport::fromJson($empty->toJson())->toArray())->toBe($empty->toArray());
    $usage = VerificationReport::error('bad manifest', ['manifest' => 'missing.json']);
    expect(VerificationReport::fromJson($usage->toJson())->toArray())->toBe($usage->toArray());
});
