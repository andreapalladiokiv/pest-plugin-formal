<?php

declare(strict_types=1);

use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Obligation\LeanObligationGenerator;
use Pest\Formal\Proof\ProofDefinition;
use Pest\Formal\Property\PropertyVerifier;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\VerificationStatus;
use PestFormalFixture\Domain\KilledFileSystemOutcome;
use PestFormalFixture\Domain\SafeOutcome;

use function Pest\Formal\integer;

require_once __DIR__ . '/../../fixtures/domain/DangerousNames.php';

/**
 * @return list<VariableBinding>
 */
function refundPropertyBindings(): array
{
    return [
        new VariableBinding('captured', ExpressionType::Integer),
        new VariableBinding('refunded', ExpressionType::Integer),
        new VariableBinding('amount', ExpressionType::Integer),
    ];
}

it('generates deterministic hygienic Lean obligations matching reviewed fixtures', function (): void {
    $assumption = fn($captured, $refunded, $amount)
        => 0 <= $refunded && $refunded <= $captured
        && 0 < $amount && $amount <= $captured - $refunded;
    $conclusion = fn($captured, $refunded, $amount)
        => $refunded + $amount <= $captured;
    $property = (new PropertyParser())->parse(
        'an accepted refund preserves the captured amount limit',
        refundPropertyBindings(),
        $assumption,
        $conclusion,
    );

    $generator = new LeanObligationGenerator();
    $first = $generator->generate($property);
    $second = $generator->generate($property);

    $root = Tools::root() . '/tests/Fixtures/obligations';
    expect($first->proposition)->toBe(trim((string) file_get_contents($root . '/refund-cap.proposition.txt')));
    expect($generator->proposition($property))->toBe($first->proposition);
    expect($first->source)->toBe((string) file_get_contents($root . '/refund-cap.lean'));
    expect($second->source)->toBe($first->source);
    expect($first->hygienicNames)->toBe([
        'captured' => 'v0_captured',
        'refunded' => 'v1_refunded',
        'amount' => 'v2_amount',
    ]);
    expect($generator->contradictionProbe($property)->source)->not->toBe($first->source);
});

it('hygienically renames variables that collide with Lean keywords or generated prefixes', function (): void {
    $bindings = [
        new VariableBinding('omega', ExpressionType::Integer),
        new VariableBinding('Int', ExpressionType::Integer),
        new VariableBinding('v0_omega', ExpressionType::Integer),
        new VariableBinding('and', ExpressionType::Boolean),
    ];
    $assumption = fn($omega, $Int, $v0_omega, $and) => $omega + $Int <= $v0_omega;
    $conclusion = fn($omega, $Int, $v0_omega, $and) => $Int + $omega <= $v0_omega;
    $property = (new PropertyParser())->parse('hygiene', $bindings, $assumption, $conclusion);

    $generated = (new LeanObligationGenerator())->generate($property);

    expect(array_values($generated->hygienicNames))->toBe(['v0_omega', 'v1_Int', 'v2_v0_omega', 'v3_and']);
    expect(count(array_unique(array_values($generated->hygienicNames))))->toBe(4);
    expect($generated->declaration)->toMatch('/^PestFormalGenerated\.obligation_[0-9a-f]{16}$/');
});

it('proves the README refund property with omega through the DSL', function (): void {
    $base = Tools::buildDirectory('property-refund');
    $definition = new ProofDefinition('an accepted refund preserves the captured amount limit');
    $definition
        ->in($base)
        ->forAll(
            captured: integer(),
            refunded: integer(),
            amount: integer(),
        )
        ->assuming(
            fn($captured, $refunded, $amount)
                => 0 <= $refunded && $refunded <= $captured
                && 0 < $amount && $amount <= $captured - $refunded,
        )
        ->that(
            fn($captured, $refunded, $amount)
                => $refunded + $amount <= $captured,
        );

    expect($definition->isProperty())->toBeTrue();
    $result = $definition->verify();

    expect($result->status)->toBe(VerificationStatus::Verified, $result->describe());
    expect($result->isVerified())->toBeTrue();
    expect($result->inspection?->kind->value)->toBe('theorem');
    expect($result->inspection?->statementMatches)->toBeTrue();
    expect($result->expectedProposition)->toContain('v0_captured');
})->group('lean');

it('fails verification when the upper bound is removed and never calls it a counterexample', function (): void {
    $assumption = fn($captured, $refunded, $amount)
        => 0 <= $refunded && $refunded <= $captured && 0 < $amount;
    $conclusion = fn($captured, $refunded, $amount)
        => $refunded + $amount <= $captured;
    $property = (new PropertyParser())->parse('missing upper bound', refundPropertyBindings(), $assumption, $conclusion);
    $base = Tools::buildDirectory('property-missing-bound');

    $result = (new PropertyVerifier())->verify($property, temporaryBaseDirectory: $base);

    expect($result->isVerified())->toBeFalse();
    expect($result->status)->toBe(VerificationStatus::ProofFailed);
    expect($result->status->value)->not->toContain('counterexample');
    expect((string) $result->message)->not->toContain('counterexample');
})->group('lean');

it('flags contradictory assumptions in the supported linear fragment', function (): void {
    $bindings = [new VariableBinding('x', ExpressionType::Integer)];
    $assumption = fn($x) => 0 <= $x && $x < 0;
    $conclusion = fn($x) => $x < 1;
    $property = (new PropertyParser())->parse('contradictory assumptions', $bindings, $assumption, $conclusion);
    $base = Tools::buildDirectory('property-contradiction');

    $result = (new PropertyVerifier())->verify($property, temporaryBaseDirectory: $base);

    expect($result->isVerified())->toBeFalse();
    expect($result->status)->toBe(VerificationStatus::ContradictoryAssumptions);
    expect($result->message)->toContain('contradictory');
})->group('lean');

it('proves and probes Boolean obligation shapes with simp_all and omega', function (): void {
    $boolBindings = [
        new VariableBinding('a', ExpressionType::Boolean),
        new VariableBinding('b', ExpressionType::Boolean),
    ];
    $base = Tools::buildDirectory('property-boolean-shapes');

    $andImpliesLeft = (new PropertyParser())->parse(
        'a and b implies a',
        $boolBindings,
        fn($a, $b) => $a && $b,
        fn($a, $b) => $a,
    );
    $left = (new PropertyVerifier())->verify($andImpliesLeft, temporaryBaseDirectory: $base . '/and-left');
    expect($left->status)->toBe(VerificationStatus::Verified, $left->describe());
    expect($left->isVerified())->toBeTrue();

    $impliesTrue = (new PropertyParser())->parse(
        'a implies true',
        $boolBindings,
        fn($a, $b) => $a,
        fn($a, $b) => true,
    );
    $trueResult = (new PropertyVerifier())->verify($impliesTrue, temporaryBaseDirectory: $base . '/implies-true');
    expect($trueResult->status)->toBe(VerificationStatus::Verified, $trueResult->describe());
    expect($trueResult->isVerified())->toBeTrue();

    $falseImpliesA = (new PropertyParser())->parse(
        'false implies a',
        $boolBindings,
        fn($a, $b) => false,
        fn($a, $b) => $a,
    );
    $falseResult = (new PropertyVerifier())->verify($falseImpliesA, temporaryBaseDirectory: $base . '/false-implies');
    expect($falseResult->status)->toBe(VerificationStatus::ContradictoryAssumptions);
    expect($falseResult->isVerified())->toBeFalse();

    $andFalseImpliesB = (new PropertyParser())->parse(
        'a and false implies b',
        $boolBindings,
        fn($a, $b) => $a && false,
        fn($a, $b) => $b,
    );
    $andFalseResult = (new PropertyVerifier())->verify($andFalseImpliesB, temporaryBaseDirectory: $base . '/and-false');
    expect($andFalseResult->status)->toBe(VerificationStatus::ContradictoryAssumptions);
    expect($andFalseResult->isVerified())->toBeFalse();

    $integerContradiction = (new PropertyParser())->parse(
        'x positive and false is contradictory',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x) => $x > 0 && false,
        fn($x) => $x > 0,
    );
    $integerResult = (new PropertyVerifier())->verify($integerContradiction, temporaryBaseDirectory: $base . '/integer-false');
    expect($integerResult->status)->toBe(VerificationStatus::ContradictoryAssumptions);
    expect($integerResult->isVerified())->toBeFalse();

    $invalid = (new PropertyParser())->parse(
        'a implies a and b is invalid',
        $boolBindings,
        fn($a, $b) => $a,
        fn($a, $b) => $a && $b,
    );
    $invalidResult = (new PropertyVerifier())->verify($invalid, temporaryBaseDirectory: $base . '/invalid');
    expect($invalidResult->status)->toBe(VerificationStatus::ProofFailed);
    expect($invalidResult->isVerified())->toBeFalse();
    expect($invalidResult->status)->not->toBe(VerificationStatus::ContradictoryAssumptions);
})->group('lean');

it('never turns a killed contradiction probe into a cached proof and accepts only rechecked satisfiability', function (): void {
    $base = Tools::buildDirectory('property-probe-killed');
    $realLake = (new \Pest\Formal\Lean\ProcessRunner())->resolveExecutable('lake', Tools::root());
    expect($realLake)->not->toBeNull();

    $fakeBin = $base . '/fake-bin';
    Tools::ensureDirectory($fakeBin);
    $stateFile = $base . '/killed-once';
    file_put_contents(
        $fakeBin . '/lake',
        "#!/bin/sh\n"
        . "if [ \"\$1\" = \"build\" ] && grep -q 'Generated contradiction probe' \"\$PWD/lean/GeneratedObligation.lean\" 2>/dev/null && [ ! -f " . escapeshellarg($stateFile) . " ]; then\n"
        . "  touch " . escapeshellarg($stateFile) . "\n"
        . "  kill -9 \$\$\n"
        . "fi\n"
        . 'exec ' . escapeshellarg((string) $realLake) . ' "$@"' . "\n",
    );
    chmod($fakeBin . '/lake', 0o755);

    $bindings = [new VariableBinding('x', ExpressionType::Integer)];
    $assumption = fn($x) => 0 < $x && $x < 0;
    $conclusion = fn($x) => $x === 5;
    $property = (new PropertyParser())->parse('killed contradiction probe', $bindings, $assumption, $conclusion);
    $cache = $base . '/cache';
    $previousPath = getenv('PATH');
    putenv('PATH=' . $fakeBin . PATH_SEPARATOR . (is_string($previousPath) && $previousPath !== '' ? $previousPath : '/usr/bin:/bin'));

    try {
        $killed = (new PropertyVerifier())->verify(
            $property,
            temporaryBaseDirectory: $base . '/first',
            cacheDirectory: $cache,
        );
        expect($killed->isVerified())->toBeFalse();
        expect($killed->status)->toBe(VerificationStatus::ProcessFailure);
        expect($killed->message)->toContain('process failed');

        $recovered = (new PropertyVerifier())->verify(
            $property,
            temporaryBaseDirectory: $base . '/second',
            cacheDirectory: $cache,
        );
        expect($recovered->isVerified())->toBeFalse();
        expect($recovered->status)->toBe(VerificationStatus::ContradictoryAssumptions);
    } finally {
        if (is_string($previousPath)) {
            putenv('PATH=' . $previousPath);
        } else {
            putenv('PATH');
        }
    }
})->group('lean');

it('reports undecided bounded Diophantine assumptions as satisfiability_unknown instead of verified', function (): void {
    $bindings = [
        new VariableBinding('x', ExpressionType::Integer),
        new VariableBinding('y', ExpressionType::Integer),
    ];
    $assumption = fn($x, $y)
        => 27 <= $x + $x + $x + $x + $x + $x + $x + $x + $x + $x + $x + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y
        && $x + $x + $x + $x + $x + $x + $x + $x + $x + $x + $x + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y <= 45
        && -10 <= $x + $x + $x + $x + $x + $x + $x - $y - $y - $y - $y - $y - $y - $y - $y - $y
        && $x + $x + $x + $x + $x + $x + $x - $y - $y - $y - $y - $y - $y - $y - $y - $y <= 4;
    $conclusion = fn($x, $y) => $x + $x + $x + $x + $x + $x + $x - $y - $y - $y - $y - $y - $y - $y - $y - $y <= 4;
    $property = (new PropertyParser())->parse('undecided bounded Diophantine assumptions', $bindings, $assumption, $conclusion);
    $base = Tools::buildDirectory('property-diophantine-satisfiability');

    $result = (new PropertyVerifier())->verify($property, temporaryBaseDirectory: $base, cacheEnabled: false);

    expect($result->isVerified())->toBeFalse();
    expect($result->status)->toBe(VerificationStatus::SatisfiabilityUnknown);
    expect($result->message)->toContain('satisfiability is not established');
    expect($result->message)->toContain('->satisfiedBy');
    expect($result->message)->toContain('Z3');
    expect($result->message)->toContain('simplify');
})->group('lean');

it('verifies a sum of five positive variables as a property (#45)', function (): void {
    $base = Tools::buildDirectory('property-five-positive');
    $definition = new ProofDefinition('a sum of five positive variables is positive');
    $definition
        ->in($base)
        ->forAll(
            a: integer(),
            b: integer(),
            c: integer(),
            d: integer(),
            e: integer(),
        )
        ->assuming(
            fn($a, $b, $c, $d, $e)
                => 0 < $a && 0 < $b && 0 < $c && 0 < $d && 0 < $e,
        )
        ->that(
            fn($a, $b, $c, $d, $e)
                => 0 < $a + $b + $c + $d + $e,
        );

    $result = $definition->verify();

    expect($result->status)->toBe(VerificationStatus::Verified, $result->describe());
    expect($result->isVerified())->toBeTrue();
})->group('lean');

it('verifies a property whose equality defines gross from net (#45)', function (): void {
    $base = Tools::buildDirectory('property-defined-gross');
    $definition = new ProofDefinition('gross defined as net plus 37 is larger than net');
    $definition
        ->in($base)
        ->forAll(
            net: integer(),
            gross: integer(),
        )
        ->assuming(
            fn($net, $gross)
                => 1000 <= $net && $gross === $net + 30 + 7,
        )
        ->that(
            fn($net, $gross)
                => $net < $gross,
        );

    $result = $definition->verify();

    expect($result->status)->toBe(VerificationStatus::Verified, $result->describe());
    expect($result->isVerified())->toBeTrue();
})->group('lean');

it('verifies a chain of strict inequalities without satisfiedBy (#49)', function (): void {
    $base = Tools::buildDirectory('property-strict-inequality-chain');
    $definition = new ProofDefinition('endpoints of a strict inequality chain are ordered');
    $definition
        ->in($base)
        ->forAll(
            a: integer(),
            b: integer(),
            c: integer(),
            d: integer(),
            e: integer(),
        )
        ->assuming(
            fn($a, $b, $c, $d, $e)
                => 0 < $a && $a < $b && $b < $c && $c < $d && $d < $e,
        )
        ->that(
            fn($a, $b, $c, $d, $e)
                => $a < $e,
        );

    $result = $definition->verify();

    expect($result->status)->toBe(VerificationStatus::Verified, $result->describe());
    expect($result->isVerified())->toBeTrue();
})->group('lean');

it('verifies an offset inequality chain without satisfiedBy (#49)', function (): void {
    $base = Tools::buildDirectory('property-offset-inequality-chain');
    $definition = new ProofDefinition('offset inequality chain orders the endpoints');
    $definition
        ->in($base)
        ->forAll(
            a: integer(),
            b: integer(),
            c: integer(),
        )
        ->assuming(
            fn($a, $b, $c)
                => 1000 <= $a && $a + 500 <= $b && $b + 500 <= $c,
        )
        ->that(
            fn($a, $b, $c)
                => $a < $c,
        );

    $result = $definition->verify();

    expect($result->status)->toBe(VerificationStatus::Verified, $result->describe());
    expect($result->isVerified())->toBeTrue();
})->group('lean');

it('accepts a user-supplied assignment only after DeclaredSemantics rechecks it (#45)', function (): void {
    $base = Tools::buildDirectory('property-supplied-assignment');
    $definition = new ProofDefinition('a supplied Diophantine assignment establishes satisfiability');
    $definition
        ->in($base)
        ->forAll(
            x: integer(),
            y: integer(),
        )
        ->assuming(
            fn($x, $y)
                => $x + $x + $x + $x + $x + $x + $x + $x + $x + $x + $x
                + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y === 1000000007,
        )
        ->that(
            fn($x, $y)
                => true,
        )
        ->satisfiedBy(['x' => 90909088, 'y' => 3]);

    $result = $definition->verify();

    expect($result->status)->toBe(VerificationStatus::Verified, $result->describe());
    expect($result->isVerified())->toBeTrue();
})->group('lean');

it('fails closed when satisfiedBy() assignment does not satisfy the assumptions (#50)', function (): void {
    $definition = new ProofDefinition('positive x implies nonnegative x');
    $definition
        ->forAll(x: integer())
        ->assuming(fn($x) => 0 < $x)
        ->that(fn($x) => 0 <= $x)
        ->satisfiedBy(['x' => -5]);

    $result = $definition->verify();

    expect($result->isVerified())->toBeFalse();
    expect($result->status)->toBe(VerificationStatus::InvalidStatement);
    expect($result->message)->toContain("['x' => -5]")
        ->toContain('does not satisfy the assumptions')
        ->toContain('positive x implies nonnegative x');
});

it('reports invalid supplied assignments with reasons instead of searching (#50)', function (): void {
    $bindings = [
        new VariableBinding('x', ExpressionType::Integer),
        new VariableBinding('y', ExpressionType::Integer),
    ];
    $property = (new PropertyParser())->parse(
        'invalid supplied assignment reasons',
        $bindings,
        fn($x, $y) => 0 < $x && 0 < $y,
        fn($x, $y) => true,
    );
    $verifier = new PropertyVerifier();

    $cases = [
        'non-satisfying' => [$property->satisfiedBy(['x' => 1, 'y' => -2]), "['x' => 1, 'y' => -2]", 'does not satisfy the assumptions'],
        'missing' => [$property->satisfiedBy(['x' => 1]), "['x' => 1]", 'Missing assignment for variable y.'],
        'unknown' => [$property->satisfiedBy(['x' => 1, 'y' => 1, 'z' => 1]), "['x' => 1, 'y' => 1, 'z' => 1]", 'Unknown assignment variable: z'],
        'wrong type' => [$property->satisfiedBy(['x' => 1.5, 'y' => 1]), "['x' => 1.5, 'y' => 1]", 'Assignment for integer variable x must be an integer or decimal string.'],
        'malformed integer string' => [$property->satisfiedBy(['x' => 'not-an-integer', 'y' => 1]), "['x' => 'not-an-integer', 'y' => 1]", 'Invalid decimal integer: not-an-integer'],
    ];

    foreach ($cases as $name => [$invalid, $assignment, $reason]) {
        $result = $verifier->verify($invalid);

        expect($result->isVerified())->toBeFalse($name);
        expect($result->status)->toBe(VerificationStatus::InvalidStatement, $name);
        expect((string) $result->message)->toContain($assignment)->toContain($reason);
    }
});

it('reports satisfiedBy() assignments without variable names instead of crashing (#57)', function (array $assignment, string $shown): void {
    $definition = new ProofDefinition('positive x implies nonnegative x');
    $definition
        ->forAll(x: integer())
        ->assuming(fn($x) => 0 < $x)
        ->that(fn($x) => 0 <= $x)
        ->satisfiedBy($assignment);

    $result = $definition->verify();

    expect($result->isVerified())->toBeFalse();
    expect($result->status)->toBe(VerificationStatus::InvalidStatement);
    expect($result->message)
        ->toContain($shown)
        ->toContain('must be keyed by variable name')
        ->toContain('positive x implies nonnegative x');
})->with([
    'list without names' => [[5], '[5]'],
    'mixed named and unnamed' => [['x' => 1, 5], "['x' => 1, 5]"],
]);

it('reports temporary build failures as process_failure and recomputes when the toolchain recovers', function (): void {
    $base = Tools::buildDirectory('property-temporary-build-failure');
    $realLake = (new \Pest\Formal\Lean\ProcessRunner())->resolveExecutable('lake', Tools::root());
    expect($realLake)->not->toBeNull();

    $fakeBin = $base . '/fake-bin';
    Tools::ensureDirectory($fakeBin);
    $stateFile = $base . '/failed-once';
    file_put_contents(
        $fakeBin . '/lake',
        "#!/bin/sh\n"
        . "if [ \"\$1\" = \"build\" ] && [ ! -f " . escapeshellarg($stateFile) . " ]; then\n"
        . "  touch " . escapeshellarg($stateFile) . "\n"
        . "  echo 'error: no space left on device' >&2\n"
        . "  exit 1\n"
        . "fi\n"
        . 'exec ' . escapeshellarg((string) $realLake) . ' "$@"' . "\n",
    );
    chmod($fakeBin . '/lake', 0o755);

    $bindings = [new VariableBinding('x', ExpressionType::Integer)];
    $assumption = fn($x) => 0 < $x;
    $conclusion = fn($x) => 0 <= $x;
    $property = (new PropertyParser())->parse('temporary toolchain failure', $bindings, $assumption, $conclusion);
    $cache = $base . '/cache';
    $previousPath = getenv('PATH');
    putenv('PATH=' . $fakeBin . PATH_SEPARATOR . (is_string($previousPath) && $previousPath !== '' ? $previousPath : '/usr/bin:/bin'));

    try {
        $failed = (new PropertyVerifier())->verify(
            $property,
            temporaryBaseDirectory: $base . '/first',
            cacheDirectory: $cache,
        );
        expect($failed->isVerified())->toBeFalse();
        expect($failed->status)->toBe(VerificationStatus::ProcessFailure);
        expect($failed->message)->toContain('process failed')
            ->toContain('no space left on device');
        expect($failed->isCacheHit())->toBeFalse();
        expect($failed->cacheKey)->toBeNull();

        $recovered = (new PropertyVerifier())->verify(
            $property,
            temporaryBaseDirectory: $base . '/second',
            cacheDirectory: $cache,
        );
        expect($recovered->isVerified())->toBeTrue($recovered->describe());
        expect($recovered->status)->toBe(VerificationStatus::Verified);
        expect($recovered->isCacheHit())->toBeFalse();

        $cached = (new PropertyVerifier())->verify(
            $property,
            temporaryBaseDirectory: $base . '/third',
            cacheDirectory: $cache,
        );
        expect($cached->isVerified())->toBeTrue($cached->describe());
        expect($cached->isCacheHit())->toBeTrue();
        expect($cached->cacheKey)->toBe($recovered->cacheKey);
    } finally {
        if (is_string($previousPath)) {
            putenv('PATH=' . $previousPath);
        } else {
            putenv('PATH');
        }
    }
})->group('lean');

it('preserves cache metadata when a tactic-failed property result is cached', function (): void {
    $base = Tools::buildDirectory('property-proof-failed-cache');
    $bindings = [new VariableBinding('x', ExpressionType::Integer)];
    $assumption = fn($x) => 0 <= $x;
    $conclusion = fn($x) => $x < 0;
    $property = (new PropertyParser())->parse('unprovable cached property', $bindings, $assumption, $conclusion);
    $cache = $base . '/cache';

    $cold = (new PropertyVerifier())->verify($property, temporaryBaseDirectory: $base . '/cold', cacheDirectory: $cache);
    expect($cold->status)->toBe(VerificationStatus::ProofFailed);
    expect($cold->isCacheHit())->toBeFalse();
    expect($cold->cacheKey)->not->toBeNull();

    $warm = (new PropertyVerifier())->verify($property, temporaryBaseDirectory: $base . '/warm', cacheDirectory: $cache);
    expect($warm->status)->toBe(VerificationStatus::ProofFailed);
    expect($warm->isCacheHit())->toBeTrue();
    expect($warm->cacheKey)->toBe($cold->cacheKey);
})->group('lean');


it('reports generated Lean source that does not compile as elaboration_failed instead of proof_failed', function (): void {
    $base = Tools::buildDirectory('property-generated-elaboration-failure');
    $fakeBin = $base . '/fake-bin';
    Tools::ensureDirectory($fakeBin);
    $script = <<<'SH'
#!/bin/sh
if [ "$1" = "build" ]; then
  echo 'error: lean/GeneratedObligation.lean:5:2: Unknown identifier `brokenGenerated`' >&2
  exit 1
fi
exit 0
SH;
    file_put_contents($fakeBin . '/lake', $script . "\n");
    chmod($fakeBin . '/lake', 0o755);

    $bindings = [new VariableBinding('x', ExpressionType::Integer)];
    $assumption = fn($x) => 0 <= $x;
    $conclusion = fn($x) => $x >= 0;
    $property = (new PropertyParser())->parse('invalid generated source', $bindings, $assumption, $conclusion);
    $previousPath = getenv('PATH');
    putenv('PATH=' . $fakeBin . PATH_SEPARATOR . (is_string($previousPath) && $previousPath !== '' ? $previousPath : '/usr/bin:/bin'));

    try {
        $result = (new PropertyVerifier())->verify(
            $property,
            temporaryBaseDirectory: $base . '/project',
            cacheEnabled: false,
        );
    } finally {
        if (is_string($previousPath)) {
            putenv('PATH=' . $previousPath);
        } else {
            putenv('PATH');
        }
    }

    expect($result->isVerified())->toBeFalse();
    expect($result->status)->toBe(VerificationStatus::ElaborationFailed);
    expect($result->status)->not->toBe(VerificationStatus::ProofFailed);
    expect($result->message)->not->toContain('could not prove');
    expect($result->diagnostics)->not->toBeEmpty();
    expect($result->diagnostics[0]->message)->toContain('Unknown identifier');
})->group('lean');

it('classifies proofs with environment-like variable names without process failures', function (): void {
    $base = Tools::buildDirectory('property-environment-like-variable-names');
    $killedBindings = [new VariableBinding('killed', ExpressionType::Integer)];
    $assumeZeroKilled = fn($killed) => 0 <= $killed;
    $concludeFiveKilled = fn($killed) => 5 <= $killed;
    $assumePositiveKilled = fn($killed) => 1 <= $killed;
    $concludeNonNegativeKilled = fn($killed) => 0 <= $killed;

    $proofFailed = (new PropertyVerifier())->verify(
        (new PropertyParser())->parse('killed proof failure', $killedBindings, $assumeZeroKilled, $concludeFiveKilled),
        temporaryBaseDirectory: $base . '/proof-failed',
        cacheEnabled: false,
    );
    expect($proofFailed->status)->toBe(VerificationStatus::ProofFailed, $proofFailed->describe());
    expect($proofFailed->message ?? '')->not->toContain('process failed');

    $xBindings = [new VariableBinding('x', ExpressionType::Integer)];
    $assumeZeroX = fn($x) => 0 <= $x;
    $concludeFiveX = fn($x) => 5 <= $x;
    $controlProofFailed = (new PropertyVerifier())->verify(
        (new PropertyParser())->parse('ordinary proof failure', $xBindings, $assumeZeroX, $concludeFiveX),
        temporaryBaseDirectory: $base . '/control-proof-failed',
        cacheEnabled: false,
    );
    expect($controlProofFailed->status)->toBe($proofFailed->status);

    $contradiction = (new PropertyVerifier())->verify(
        (new PropertyParser())->parse('killed satisfiable assumption', $killedBindings, $assumePositiveKilled, $concludeNonNegativeKilled),
        temporaryBaseDirectory: $base . '/satisfiable',
        cacheEnabled: false,
    );
    expect($contradiction->status)->toBe(VerificationStatus::Verified, $contradiction->describe());
    expect($contradiction->isVerified())->toBeTrue();

    $namedBindings = [
        new VariableBinding('permission_denied', ExpressionType::Integer),
        new VariableBinding('file_system', ExpressionType::Integer),
    ];
    $assumeNamed = fn($permission_denied, $file_system) => 0 <= $permission_denied && 0 <= $file_system;
    $concludeNamed = fn($permission_denied, $file_system) => 5 <= $permission_denied;
    $namedProofFailed = (new PropertyVerifier())->verify(
        (new PropertyParser())->parse('underscore environment words', $namedBindings, $assumeNamed, $concludeNamed),
        temporaryBaseDirectory: $base . '/underscore-names',
        cacheEnabled: false,
    );
    expect($namedProofFailed->status)->toBe(VerificationStatus::ProofFailed, $namedProofFailed->describe());
    expect($namedProofFailed->message ?? '')->not->toContain('process failed');
})->group('lean');

it('classifies enum proof outcomes independently of enum and case names', function (): void {
    $base = Tools::buildDirectory('property-environment-like-enum-names');
    $safeBindings = [new VariableBinding('outcome', ExpressionType::Enum, enumClass: SafeOutcome::class)];
    $safeAssumption = fn($outcome) => $outcome === SafeOutcome::first;
    $safeConclusion = fn($outcome) => $outcome === SafeOutcome::second;
    $dangerBindings = [new VariableBinding('outcome', ExpressionType::Enum, enumClass: KilledFileSystemOutcome::class)];
    $dangerAssumption = fn($outcome) => $outcome === KilledFileSystemOutcome::killed;
    $dangerConclusion = fn($outcome) => $outcome === KilledFileSystemOutcome::file_system;

    $safe = (new PropertyVerifier())->verify(
        (new PropertyParser())->parse('safe enum outcome', $safeBindings, $safeAssumption, $safeConclusion),
        temporaryBaseDirectory: $base . '/safe',
        cacheEnabled: false,
    );
    $danger = (new PropertyVerifier())->verify(
        (new PropertyParser())->parse('dangerous enum outcome', $dangerBindings, $dangerAssumption, $dangerConclusion),
        temporaryBaseDirectory: $base . '/dangerous',
        cacheEnabled: false,
    );

    expect($safe->status)->toBe(VerificationStatus::ProofFailed, $safe->describe());
    expect($danger->status)->toBe($safe->status, $danger->describe());
    expect($danger->status)->not->toBe(VerificationStatus::ProcessFailure);
})->group('lean');
