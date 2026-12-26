<?php

declare(strict_types=1);

use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\AxiomPolicy;
use Pest\Formal\Verification\TheoremVerifier;
use Pest\Formal\Verification\VerificationStatus;

uses()->group('lean');

function verifierProject(string $name = 'verification-project'): LeanProject
{
    $directory = Tools::buildDirectory($name);
    Tools::copyDirectory(Tools::root() . '/tests/Fixtures/lean-runner/verify', $directory);

    return new LeanProject($directory, 'VerificationCases');
}

it('accepts a complete theorem with the expected proposition', function (): void {
    $result = (new TheoremVerifier())->verify(
        verifierProject(),
        'VerificationCases.complete',
        '2 + 2 = 4',
    );

    expect($result->status)->toBe(VerificationStatus::Verified, $result->describe());
    expect($result->isVerified())->toBeTrue();
    expect($result->inspection?->kind->value)->toBe('theorem');
    expect($result->inspection?->statementMatches)->toBeTrue();
    expect($result->disallowedAxioms)->toBe([]);
});

function collisionProject(string $name): LeanProject
{
    $directory = Tools::buildDirectory($name);
    Tools::copyDirectory(Tools::root() . '/tests/Fixtures/lean-runner/collision', $directory);

    return new LeanProject($directory, 'Collision');
}

it('verifies a theorem whose type shares a name with a Lean internal (#52)', function (): void {
    $result = (new TheoremVerifier())->verify(
        collisionProject('verifier-issue-52-collision'),
        'expr_refl',
        '∀ e : Expr, e.n = e.n',
        cacheEnabled: false,
    );

    expect($result->status)->toBe(VerificationStatus::Verified, $result->describe());
    expect($result->isVerified())->toBeTrue();
    expect($result->inspection?->statementMatches)->toBeTrue();
    expect($result->inspection?->expectedError)->toBeNull();
    expect($result->inspection?->proposition)->toContain('Expr');
});

it('reports an unelaboratable expected proposition for a name-colliding type as invalid_statement (#52)', function (string $expected): void {
    $result = (new TheoremVerifier())->verify(
        collisionProject('verifier-issue-52-invalid-' . md5($expected)),
        'expr_refl',
        $expected,
        cacheEnabled: false,
    );

    expect($result->status)->toBe(VerificationStatus::InvalidStatement, $result->describe());
    expect($result->status)->not->toBe(VerificationStatus::ProcessFailure);
    expect($result->isVerified())->toBeFalse();
    expect($result->inspection?->statementMatches)->toBeNull();
    expect($result->inspection?->expectedError)->not->toBeNull();
    expect($result->message)->toContain('could not be elaborated');
})->with([
    'unknown identifier' => '∀ e : Expr, NoSuchName = e.n',
    'unknown field' => '∀ e : Expr, e.missing = e.missing',
]);

function truthProject(string $name): LeanProject
{
    $directory = Tools::buildDirectory($name);
    Tools::copyDirectory(Tools::root() . '/tests/Fixtures/lean-runner/truth', $directory);

    return new LeanProject($directory, 'Truth');
}

it('rejects expected propositions containing NUL bytes instead of truncating them', function (string $expected): void {
    $result = (new TheoremVerifier())->verify(
        truthProject('verifier-nul-' . md5($expected)),
        'Truth.alwaysTrue',
        $expected,
        cacheEnabled: false,
    );

    expect($result->status)->toBe(VerificationStatus::InvalidStatement, $result->describe());
    expect($result->isVerified())->toBeFalse();
    expect($result->inspection?->statementMatches)->toBeNull();
    expect($result->message)->toContain('could not be elaborated');
})->with([
    'True NUL junk' => ["True\0junk"],
    'False NUL junk' => ["False\0junk"],
]);

it('classifies elaboration errors after newline junk as invalid statements', function (): void {
    $result = (new TheoremVerifier())->verify(
        truthProject('verifier-newline-junk'),
        'Truth.alwaysTrue',
        "True\njunk",
        cacheEnabled: false,
    );

    expect($result->status)->toBe(VerificationStatus::InvalidStatement, $result->describe());
    expect($result->isVerified())->toBeFalse();
    expect($result->inspection?->statementMatches)->toBeNull();
    expect($result->message)->toContain('could not be elaborated');
});

it('still verifies and mismatches valid expected propositions unchanged', function (): void {
    $verifier = new TheoremVerifier();

    $verified = $verifier->verify(truthProject('verifier-truth-true'), 'Truth.alwaysTrue', 'True', cacheEnabled: false);
    expect($verified->status)->toBe(VerificationStatus::Verified, $verified->describe());
    expect($verified->isVerified())->toBeTrue();

    $mismatch = $verifier->verify(truthProject('verifier-truth-false'), 'Truth.alwaysTrue', 'False', cacheEnabled: false);
    expect($mismatch->status)->toBe(VerificationStatus::StatementMismatch, $mismatch->describe());
    expect($mismatch->isVerified())->toBeFalse();
});

it('rejects a missing declaration name', function (): void {
    $result = (new TheoremVerifier())->verify(
        verifierProject('verifier-missing'),
        'VerificationCases.doesNotExist',
        '2 + 2 = 4',
    );

    expect($result->status)->toBe(VerificationStatus::DeclarationNotFound);
    expect($result->isVerified())->toBeFalse();
    expect($result->describe())->toContain('VerificationCases.doesNotExist');
});

it('rejects a declaration that is not a theorem', function (): void {
    $result = (new TheoremVerifier())->verify(
        verifierProject('verifier-not-theorem'),
        'VerificationCases.notATheorem',
    );

    expect($result->status)->toBe(VerificationStatus::NotATheorem);
    expect($result->isVerified())->toBeFalse();
    expect($result->message)->toContain('definition');
});

it('rejects direct and indirect sorry', function (string $declaration): void {
    $result = (new TheoremVerifier())->verify(
        verifierProject('verifier-' . strtolower($declaration)),
        "VerificationCases.{$declaration}",
        '1 + 1 = 2',
    );

    expect($result->status)->toBe(VerificationStatus::DisallowedAxiom);
    expect($result->isVerified())->toBeFalse();
    expect($result->disallowedAxioms)->toContain('sorryAx');
    expect($result->message)->toContain('sorry');
})->with(['directSorry', 'indirectSorry']);

it('rejects custom axioms directly and transitively', function (string $declaration): void {
    $result = (new TheoremVerifier())->verify(
        verifierProject('verifier-' . strtolower($declaration)),
        "VerificationCases.{$declaration}",
        '2 + 2 = 4',
    );

    expect($result->status)->toBe(VerificationStatus::DisallowedAxiom);
    expect($result->isVerified())->toBeFalse();
    expect($result->disallowedAxioms)->toContain('VerificationCases.customBlackBox');
})->with(['customAxiom', 'indirectCustom']);

it('rejects a mismatched expected statement', function (): void {
    $result = (new TheoremVerifier())->verify(
        verifierProject('verifier-mismatch'),
        'VerificationCases.complete',
        '2 + 2 = 5',
    );

    expect($result->status)->toBe(VerificationStatus::StatementMismatch);
    expect($result->isVerified())->toBeFalse();
    expect($result->message)->toContain('2 + 2 = 5');
    expect($result->message)->toContain('2 + 2 = 4');
});

it('rejects an unelaboratable expected statement', function (): void {
    $result = (new TheoremVerifier())->verify(
        verifierProject('verifier-invalid-statement'),
        'VerificationCases.complete',
        'not a term !!!',
    );

    expect($result->status)->toBe(VerificationStatus::InvalidStatement);
    expect($result->isVerified())->toBeFalse();
    expect($result->message)->toContain('could not be elaborated');
});

it('accepts a custom axiom only when the explicit allowlist includes it', function (): void {
    $policy = new AxiomPolicy([
        ...AxiomPolicy::STANDARD_AXIOMS,
        'VerificationCases.customBlackBox',
    ]);

    $result = (new TheoremVerifier())->verify(
        verifierProject('verifier-allowlist'),
        'VerificationCases.customAxiom',
        '2 + 2 = 4',
        $policy,
    );

    expect($result->status)->toBe(VerificationStatus::Verified, $result->describe());
    expect($result->inspection?->axioms)->toContain('VerificationCases.customBlackBox');
});

it('never allows sorryAx through an explicit allowlist', function (): void {
    $policy = new AxiomPolicy(['sorryAx', ...AxiomPolicy::STANDARD_AXIOMS]);

    $result = (new TheoremVerifier())->verify(
        verifierProject('verifier-sorry-allowlist'),
        'VerificationCases.directSorry',
        '1 + 1 = 2',
        $policy,
    );

    expect($result->status)->toBe(VerificationStatus::DisallowedAxiom);
    expect($result->disallowedAxioms)->toContain('sorryAx');
});

it('maps a missing toolchain into a failed verification result', function (): void {
    $project = verifierProject('verifier-missing-toolchain');
    $missing = new LeanProject($project->directory, 'VerificationCases', lakeBinary: '/nonexistent/lake');

    $result = (new TheoremVerifier())->verify($missing, 'VerificationCases.complete');

    expect($result->status)->toBe(VerificationStatus::MissingToolchain);
    expect($result->isVerified())->toBeFalse();
});

it('rejects placeholder or non-closed expected propositions instead of matching them', function (string $expected): void {
    $result = (new TheoremVerifier())->verify(
        verifierProject('verifier-placeholder-' . md5($expected)),
        'VerificationCases.complete',
        $expected,
        cacheEnabled: false,
    );

    expect($result->status)->toBe(VerificationStatus::InvalidStatement, $result->describe());
    expect($result->isVerified())->toBeFalse();
    expect($result->inspection?->statementMatches)->toBeNull();
    expect($result->message)->toContain('could not be elaborated');
})->with([
    '_',
    '_ = _',
    '?_',
    '?m',
    '2 + 2 = _',
    '∀ x : Int, _',
    'True ∧ _',
    'sorry',
]);
