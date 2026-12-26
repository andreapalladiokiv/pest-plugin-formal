<?php

declare(strict_types=1);

use Pest\Formal\Domain\EnumValue;
use Pest\Formal\Domain\FiniteEnum;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Dsl\SymbolicExpressionParser;
use Pest\Formal\Dsl\VariableDeclaration;
use Pest\Formal\Expression\BooleanLiteral;
use Pest\Formal\Expression\EnumCaseReference;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\MatchArm;
use Pest\Formal\Expression\MatchExpression;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Expression\VariableEnvironment;
use Pest\Formal\Expression\VariableReference;
use Pest\Formal\Obligation\LeanObligationGenerator;
use Pest\Formal\Property\PropertyVerifier;
use Pest\Formal\Semantics\DeclaredSemantics;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\VerificationStatus;
use PestFormalFixture\Domain\ExtendedPaymentState;
use PestFormalFixture\Domain\OtherState;
use PestFormalFixture\Domain\PaymentState;

require_once __DIR__ . '/../../fixtures/domain/PaymentState.php';
require_once __DIR__ . '/../../fixtures/domain/EmptyState.php';
require_once __DIR__ . '/../../fixtures/domain/CodegenEnums.php';

it('maps enum cases to distinct Lean constructors with strict case identity', function (): void {
    $enum = FiniteEnum::fromClass(PaymentState::class);

    expect($enum->caseNames())->toBe(['Pending', 'Authorized', 'Captured', 'Refunded']);
    expect(array_map(static fn(string $case): string => $enum->leanConstructor($case), $enum->caseNames()))
        ->toBe([
            'PestFormalEnum_PaymentState.case_pending',
            'PestFormalEnum_PaymentState.case_authorized',
            'PestFormalEnum_PaymentState.case_captured',
            'PestFormalEnum_PaymentState.case_refunded',
        ]);
    expect($enum->leanSource())
        ->toContain('inductive PestFormalEnum_PaymentState where')
        ->toContain('| case_pending')
        ->toContain('| case_authorized')
        ->toContain('| case_captured')
        ->toContain('| case_refunded')
        ->toContain('deriving DecidableEq, BEq, Repr');
    expect($enum->span->file)->toEndWith('fixtures/domain/PaymentState.php');

    $pending = new EnumValue(PaymentState::class, 'Pending');
    $pendingAgain = new EnumValue(PaymentState::class, 'Pending');
    $refunded = new EnumValue(PaymentState::class, 'Refunded');
    $otherOpen = new EnumValue(OtherState::class, 'Open');

    expect($pending->equals($pendingAgain))->toBeTrue();
    expect($pending->equals($refunded))->toBeFalse();
    expect($pending->equals($otherOpen))->toBeFalse();

    $bindings = [VariableDeclaration::finiteEnum(PaymentState::class)->bind('state')];
    $parsed = (new PropertyParser())->parse(
        'strict enum case identity',
        $bindings,
        fn($state) => $state === PaymentState::Pending,
        fn($state) => $state !== PaymentState::Refunded,
    );

    expect($parsed->assumption)->toBeInstanceOf(\Pest\Formal\Expression\BinaryExpression::class);
    expect($parsed->bindings[0]->type)->toBe(ExpressionType::Enum);
    expect($parsed->bindings[0]->enumClass)->toBe(PaymentState::class);
    expect(DeclaredSemantics::NAME)->toBe('pest-formal.unbounded-integers');
    expect(DeclaredSemantics::VERSION)->toBe(1);

    $semantics = new DeclaredSemantics();
    expect($semantics->replay($parsed, ['state' => $pending])->assumptionSatisfied)->toBeTrue();
    expect($semantics->replay($parsed, ['state' => $pending])->conclusionSatisfied)->toBeTrue();
    expect($semantics->replay($parsed, ['state' => new EnumValue(PaymentState::class, 'Captured')])->assumptionSatisfied)->toBeFalse();
    expect($semantics->replay($parsed, ['state' => PaymentState::Pending])->conclusionSatisfied)->toBeTrue();
});

it('canonicalizes finite enum class casing across enums, values and case references', function (): void {
    $lowerClass = strtolower(PaymentState::class);
    $enum = FiniteEnum::fromClass($lowerClass);

    expect($enum->class)->toBe(PaymentState::class);
    expect(FiniteEnum::fromClass(PaymentState::class))->toBe($enum);
    expect(FiniteEnum::fromClass('\\' . strtoupper($lowerClass)))->toBe($enum);

    $pending = new EnumValue($lowerClass, 'Pending');
    expect($pending->enumClass)->toBe(PaymentState::class);
    expect($pending->equals(new EnumValue(PaymentState::class, 'Pending')))->toBeTrue();
    expect($pending->equals(new EnumValue('\\' . $lowerClass, 'Pending')))->toBeTrue();

    $case = new EnumCaseReference($lowerClass, 'Pending');
    expect($case->enumClass)->toBe(PaymentState::class);
    expect($case->label())->toBe(PaymentState::class . '::Pending');

    $bindings = [VariableDeclaration::finiteEnum($lowerClass)->bind('state')];
    expect($bindings[0]->enumClass)->toBe(PaymentState::class);

    $property = (new PropertyParser())->parse(
        'lowercase enum declaration still compares strict canonical identity',
        $bindings,
        fn($state) => $state === PaymentState::Pending,
        fn($state) => $state !== PaymentState::Refunded,
    );
    $semantics = new DeclaredSemantics();
    $replay = $semantics->replay($property, ['state' => new EnumValue($lowerClass, 'Pending')]);
    expect($replay->assumptionSatisfied)->toBeTrue();
    expect($replay->conclusionSatisfied)->toBeTrue();
});

it('rejects strict comparisons and branches across different enum identities', function (): void {
    $environment = new VariableEnvironment([
        new VariableBinding('state', ExpressionType::Enum, enumClass: PaymentState::class),
        new VariableBinding('other', ExpressionType::Enum, enumClass: OtherState::class),
    ]);

    $differentComparison = fn($state, $other) => $state === OtherState::Open;

    expect(fn() => (new SymbolicExpressionParser())->parse($differentComparison, $environment))
        ->toThrow(ParseException::class, 'cannot compare strict enum identities PestFormalFixture\Domain\PaymentState and PestFormalFixture\Domain\OtherState');

    $differentBranch = fn($state) => match ($state) {
        PaymentState::Pending => true,
        OtherState::Open => false,
    };

    expect(fn() => (new SymbolicExpressionParser())->parse($differentBranch, $environment))
        ->toThrow(ParseException::class, 'Unsupported match branch');
});

it('checks every enum case and reports missing or unsupported branches at source locations', function (): void {
    $bindings = [VariableDeclaration::finiteEnum(PaymentState::class)->bind('state')];

    $missingStart = __LINE__ + 1;
    $missingClosure = fn($state) => match ($state) {
        PaymentState::Pending => true,
        PaymentState::Authorized => true,
        PaymentState::Captured => true,
    };

    try {
        (new SymbolicExpressionParser())->parse($missingClosure, new VariableEnvironment($bindings));
        $this->fail('Expected missing enum case to be rejected.');
    } catch (ParseException $exception) {
        expect($exception->span?->file)->toBe(__FILE__);
        expect($exception->span?->startLine)->toBe($missingStart);
        expect($exception->reason)->toContain('is not exhaustive')
            ->toContain('Refunded')
            ->toContain('fixtures/domain/PaymentState.php:');
    }

    $unsupportedLine = __LINE__ + 2;
    $unsupportedClosure = fn($state) => match ($state) {
        PaymentState::Pending === PaymentState::Pending => true,
        PaymentState::Authorized => true,
        PaymentState::Captured => true,
        PaymentState::Refunded => true,
    };

    try {
        (new SymbolicExpressionParser())->parse($unsupportedClosure, new VariableEnvironment($bindings));
        $this->fail('Expected a non-enum branch condition to be rejected.');
    } catch (ParseException $exception) {
        expect($exception->span?->file)->toBe(__FILE__);
        expect($exception->span?->startLine)->toBe($unsupportedLine);
        expect($exception->reason)->toContain('Unsupported match branch for finite enum');
    }

    $nonEnumSubjectClosure = fn($state) => match (1 === 1) {
        true => true,
        false => false,
    };

    try {
        (new SymbolicExpressionParser())->parse($nonEnumSubjectClosure, new VariableEnvironment($bindings));
        $this->fail('Expected a non-enum match subject to be rejected.');
    } catch (ParseException $exception) {
        expect($exception->reason)->toContain('Match expressions are supported only over finite enum subjects');
    }

    $wrongEnumLine = __LINE__ + 5;
    $wrongEnumClosure = fn($state) => match ($state) {
        PaymentState::Pending => true,
        PaymentState::Authorized => true,
        PaymentState::Captured => true,
        OtherState::Open => false,
    };

    try {
        (new SymbolicExpressionParser())->parse($wrongEnumClosure, new VariableEnvironment($bindings));
        $this->fail('Expected a branch from another enum to be rejected.');
    } catch (ParseException $exception) {
        expect($exception->span?->file)->toBe(__FILE__);
        expect($exception->span?->startLine)->toBe($wrongEnumLine);
        expect($exception->reason)->toContain('Unsupported match branch')
            ->toContain('OtherState::Open')
            ->toContain('PaymentState');
    }

    $defaultLine = __LINE__ + 6;
    $defaultClosure = fn($state) => match ($state) {
        PaymentState::Pending => true,
        PaymentState::Authorized => true,
        PaymentState::Captured => true,
        PaymentState::Refunded => true,
        default => false,
    };

    try {
        (new SymbolicExpressionParser())->parse($defaultClosure, new VariableEnvironment($bindings));
        $this->fail('Expected a default branch to be rejected for a finite enum.');
    } catch (ParseException $exception) {
        expect($exception->span?->file)->toBe(__FILE__);
        expect($exception->span?->startLine)->toBe($defaultLine);
        expect($exception->reason)->toContain('Default match branch is unsupported')
            ->toContain('PaymentState');
    }

    $duplicateClosure = fn($state) => match ($state) {
        PaymentState::Pending => true,
        PaymentState::Pending => false,
        PaymentState::Authorized => true,
        PaymentState::Captured => true,
        PaymentState::Refunded => true,
    };

    try {
        (new SymbolicExpressionParser())->parse($duplicateClosure, new VariableEnvironment($bindings));
        $this->fail('Expected a duplicate branch to be rejected.');
    } catch (ParseException $exception) {
        expect($exception->reason)->toContain('Duplicate match branch')
            ->toContain('PaymentState::Pending');
    }
});

it('rejects associative or mistyped match arms with clear errors', function (): void {
    $bindings = [VariableDeclaration::finiteEnum(PaymentState::class)->bind('state')];
    $property = (new PropertyParser())->parse(
        'match arm validation',
        $bindings,
        fn($state) => match ($state) {
            PaymentState::Pending => true,
            PaymentState::Authorized => true,
            PaymentState::Captured => true,
            PaymentState::Refunded => false,
        },
        fn($state) => $state !== PaymentState::Pending,
    );

    $expression = $property->assumption;
    expect($expression)->toBeInstanceOf(MatchExpression::class);

    if (! $expression instanceof MatchExpression) {
        $this->fail('Expected a MatchExpression assumption.');
    }

    $arm = $expression->arms[0];
    $case = $arm->cases[0];

    expect(fn() => new MatchArm([2 => $case], $arm->result, $arm->span))
        ->toThrow(InvalidArgumentException::class, 'list of EnumCaseReference instances');
    expect(fn() => new MatchArm([true], $arm->result, $arm->span))
        ->toThrow(InvalidArgumentException::class, 'only EnumCaseReference instances');
    expect(fn() => new MatchExpression($expression->subject, [3 => $arm], $expression->span))
        ->toThrow(InvalidArgumentException::class, 'list of MatchArm instances');
    expect(fn() => new MatchExpression($expression->subject, [new BooleanLiteral(true)], $expression->span))
        ->toThrow(InvalidArgumentException::class, 'only MatchArm instances');
});

it('reports a newly added enum case as a missing branch when a match is stale', function (): void {
    $bindings = [VariableDeclaration::finiteEnum(ExtendedPaymentState::class)->bind('state')];

    $staleClosure = fn($state) => match ($state) {
        ExtendedPaymentState::Pending => true,
        ExtendedPaymentState::Authorized => true,
        ExtendedPaymentState::Captured => true,
        ExtendedPaymentState::Refunded => true,
    };

    try {
        (new SymbolicExpressionParser())->parse($staleClosure, new VariableEnvironment($bindings));
        $this->fail('Expected a new enum case to be reported as missing.');
    } catch (ParseException $exception) {
        expect($exception->reason)->toContain('is not exhaustive')
            ->toContain('Chargeback')
            ->toContain('fixtures/domain/PaymentState.php:');
        expect($exception->span?->file)->toBe(__FILE__);
    }

    expect(fn() => (new SymbolicExpressionParser())->parse(
        fn($state) => ExtendedPaymentState::Removed === $state,
        new VariableEnvironment($bindings),
    ))->toThrow(ParseException::class, 'Unknown enum case');
});

it('generates and Lean-checks exhaustive match properties for the payment state machine', function (): void {
    $bindings = [
        VariableDeclaration::finiteEnum(PaymentState::class)->bind('state'),
        VariableDeclaration::finiteEnum(PaymentState::class)->bind('next'),
    ];

    $validTransitionClosure = fn($state, $next) => match ($state) {
        PaymentState::Pending => $next === PaymentState::Authorized,
        PaymentState::Authorized => $next === PaymentState::Captured,
        PaymentState::Captured => $next === PaymentState::Refunded,
        PaymentState::Refunded => false,
    };
    $noTransitionFromTerminal = fn($state, $next) => $state !== PaymentState::Refunded;

    $valid = (new PropertyParser())->parse(
        'a valid payment transition never leaves a terminal refunded state',
        $bindings,
        $validTransitionClosure,
        $noTransitionFromTerminal,
    );

    expect($valid->assumption)->toBeInstanceOf(MatchExpression::class);
    $generated = (new LeanObligationGenerator())->generate($valid);
    expect($generated->source)
        ->toContain('inductive PestFormalEnum_PaymentState where')
        ->toContain('| case_pending')
        ->toContain('| case_refunded')
        ->toContain('match v0_state with')
        ->toContain('PestFormalEnum_PaymentState.case_pending =>')
        ->toContain('cases v0_state <;> cases v1_next');

    $verified = (new PropertyVerifier())->verify(
        $valid,
        temporaryBaseDirectory: Tools::buildDirectory('finite-enum-valid'),
    );
    expect($verified->isVerified())->toBeTrue($verified->message ?? '');
    expect($verified->status->value)->toBe('verified');

    $incorrectTransitionClosure = fn($state, $next) => match ($state) {
        PaymentState::Pending => $next === PaymentState::Authorized,
        PaymentState::Authorized => $next === PaymentState::Captured,
        PaymentState::Captured => $next === PaymentState::Refunded,
        PaymentState::Refunded => $next === PaymentState::Captured,
    };

    $incorrect = (new PropertyParser())->parse(
        'the incorrect terminal transition is rejected',
        $bindings,
        $incorrectTransitionClosure,
        $noTransitionFromTerminal,
    );
    $failed = (new PropertyVerifier())->verify(
        $incorrect,
        temporaryBaseDirectory: Tools::buildDirectory('finite-enum-incorrect'),
    );

    expect($failed->isVerified())->toBeFalse();
    expect($failed->status->value)->toBe('proof_failed');
    expect($failed->message)->toContain('could not prove');

    $enumCase = new EnumCaseReference(PaymentState::class, 'Pending');
    expect($enumCase->label())->toBe(PaymentState::class . '::Pending');
    expect(fn() => new VariableReference('state', ExpressionType::Enum))->toThrow(InvalidArgumentException::class);
})->group('lean');

it('rejects empty finite enum bindings instead of reporting a false contradiction', function (): void {
    $bindings = [VariableDeclaration::finiteEnum(\PestFormalFixture\Domain\EmptyState::class)->bind('n')];
    $property = (new PropertyParser())->parse(
        'empty enum domain',
        $bindings,
        fn($n) => true,
        fn($n) => false,
    );

    expect(fn() => (new LeanObligationGenerator())->generate($property))
        ->toThrow(InvalidArgumentException::class, 'has no cases');

    $result = (new PropertyVerifier())->verify(
        $property,
        temporaryBaseDirectory: Tools::buildDirectory('finite-enum-empty'),
    );

    expect($result->isVerified())->toBeFalse();
    expect($result->status)->toBe(VerificationStatus::InvalidStatement);
    expect($result->status)->not->toBe(VerificationStatus::ContradictoryAssumptions);
    expect($result->message)->toContain('EmptyState')
        ->toContain('has no cases')
        ->toContain('vacuous');
});

it('documents finite enums, exhaustive match checking and strict identity', function (): void {
    $documentation = (string) file_get_contents(Tools::root() . '/docs/expressions.md');

    expect($documentation)->toContain('Finite enums and exhaustive match')
        ->toContain('finiteEnum')
        ->toContain('PaymentState::Pending')
        ->toContain('missing')
        ->toContain('case identity');
});


it('prefixes enum types and constructors to avoid Lean keywords, core names and generated recursors', function (): void {
    $base = Tools::buildDirectory('finite-enum-lean-collisions');
    $classes = [
        ['PestFormalFixture\Domain\Type', 'PestFormalEnum_Type', 'case_a'],
        ['PestFormalFixture\Domain\Option', 'PestFormalEnum_Option', 'case_a'],
        ['PestFormalFixture\Domain\Kind', 'PestFormalEnum_Kind', 'case_rec'],
    ];

    foreach ($classes as [$class, $leanType, $constructor]) {
        $bindings = [VariableDeclaration::finiteEnum($class)->bind('s')];
        $assumption = fn($s) => true;
        $conclusion = fn($s) => $s === $s;
        $property = (new PropertyParser())->parse('enum collision ' . $leanType, $bindings, $assumption, $conclusion);
        $generated = (new LeanObligationGenerator())->generate($property);

        expect($generated->source)
            ->toContain("inductive {$leanType} where")
            ->toContain("| {$constructor}")
            ->not->toContain('inductive Type where')
            ->not->toContain('inductive Option where')
            ->not->toContain('| rec');

        $result = (new PropertyVerifier())->verify(
            $property,
            temporaryBaseDirectory: $base . '/' . strtolower($leanType),
        );

        expect($result->status)->toBe(VerificationStatus::Verified, $result->describe());
        expect($result->isVerified())->toBeTrue();
    }
})->group('lean');
