<?php

declare(strict_types=1);

namespace Pest\Formal\Counterexample;

use Closure;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Semantics\DeclaredSemantics;
use Pest\Formal\Semantics\SemanticReplay;
use Pest\Formal\Witness\InvalidWitnessException;
use Pest\Formal\Witness\Witness;
use RuntimeException;

/**
 * Shrinks a witness while preserving the declared-semantics violation within
 * an explicit attempt budget. Each accepted integer value has strictly
 * smaller absolute magnitude (Booleans shrink true -> false), so the descent
 * always terminates even without exhausting the budget.
  * @api
  */
final class WitnessMinimizer
{
    public function __construct(
        private readonly DeclaredSemantics $semantics = new DeclaredSemantics(),
    ) {}

    /**
     * @param  (Closure(array<string, bool|int|\UnitEnum>, SemanticReplay): bool)|null  $preserve
     *         Optional additional predicate that must remain true for a
     *         candidate to be accepted (for example preserving PHP replay
     *         classification).
     */
    public function minimize(
        PropertySpecification $property,
        Witness $witness,
        ?MinimizationBudget $budget = null,
        ?Closure $preserve = null,
    ): MinimizationResult {
        $budget ??= new MinimizationBudget();
        $witness->assertMatches($property);

        $originalValues = $witness->values();
        $initialReplay = $this->semantics->tryReplay($property, $originalValues);

        if ($initialReplay->error !== null) {
            throw new InvalidWitnessException('Witness cannot be replayed: ' . $initialReplay->error);
        }

        if (! $initialReplay->isModelViolation()) {
            throw new InvalidWitnessException(
                'Witness does not satisfy the assumptions and violate the conclusion: ' . $initialReplay->describe(),
            );
        }

        $current = $originalValues;
        $currentWitness = $witness;
        $attempts = 0;
        $improved = false;
        $budgetExhausted = false;

        while (! $budgetExhausted) {
            $changed = false;

            foreach ($property->bindings as $binding) {
                if ($budgetExhausted) {
                    break;
                }

                $name = $binding->name;
                $value = $current[$name];

                if ($binding->type === ExpressionType::Boolean) {
                    $candidates = $value === true ? [false] : [];
                } elseif ($binding->type === ExpressionType::Enum) {
                    $candidates = [];
                } else {
                    if (! is_int($value)) {
                        throw new InvalidWitnessException("Witness assignment {$name} is not an integer.");
                    }

                    $candidates = self::integerCandidates($value);
                }

                foreach ($candidates as $candidate) {
                    if ($attempts >= $budget->maxAttempts) {
                        $budgetExhausted = true;

                        break;
                    }

                    $trial = $current;
                    $trial[$name] = $candidate;
                    $attempts++;
                    $replay = $this->semantics->tryReplay($property, $trial);

                    if (! $replay->isModelViolation()) {
                        continue;
                    }

                    if ($preserve !== null && ! $preserve($trial, $replay)) {
                        continue;
                    }

                    $current = $trial;
                    $currentWitness = Witness::forProperty(
                        $property,
                        $current,
                        $witness->reproducibility,
                        $witness->semantics,
                    );
                    $improved = true;
                    $changed = true;

                    break;
                }
            }

            if (! $changed) {
                break;
            }
        }

        $finalReplay = $this->semantics->tryReplay($property, $current);

        if (! $finalReplay->isModelViolation()) {
            throw new RuntimeException('Minimization produced a witness that no longer violates the property.');
        }

        return new MinimizationResult(
            original: $witness,
            minimized: $currentWitness,
            originalValues: $originalValues,
            minimizedValues: $current,
            attempts: $attempts,
            maxAttempts: $budget->maxAttempts,
            improved: $improved,
            budgetExhausted: $budgetExhausted,
        );
    }

    /**
     * @return list<int>
     */
    private static function integerCandidates(int $value): array
    {
        $raw = [0, 1, -1, intdiv($value, 2)];

        if ($value > 0) {
            $raw[] = $value - 1;
        } elseif ($value < 0) {
            $raw[] = $value + 1;
        }

        $candidates = [];

        foreach ($raw as $candidate) {
            if ($candidate === $value || isset($candidates[$candidate])) {
                continue;
            }

            if (! self::magnitudeSmaller($candidate, $value)) {
                continue;
            }

            $candidates[$candidate] = true;
        }

        return array_map(static fn(int $candidate): int => $candidate, array_keys($candidates));
    }

    private static function magnitudeSmaller(int $candidate, int $current): bool
    {
        $candidateAbs = BigInteger::fromInt($candidate)->isNegative()
            ? substr(BigInteger::fromInt($candidate)->toDecimal(), 1)
            : BigInteger::fromInt($candidate)->toDecimal();
        $currentAbs = BigInteger::fromInt($current)->isNegative()
            ? substr(BigInteger::fromInt($current)->toDecimal(), 1)
            : BigInteger::fromInt($current)->toDecimal();

        if (strlen($candidateAbs) !== strlen($currentAbs)) {
            return strlen($candidateAbs) < strlen($currentAbs);
        }

        return $candidateAbs < $currentAbs;
    }
}
