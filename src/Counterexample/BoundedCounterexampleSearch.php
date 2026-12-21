<?php

declare(strict_types=1);

namespace Pest\Formal\Counterexample;

use InvalidArgumentException;
use Pest\Formal\Domain\FiniteEnum;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Semantics\DeclaredSemantics;
use Pest\Formal\Source\PhpTargetPlatform;
use Pest\Formal\Verification\VerificationOutcome;
use Pest\Formal\Witness\PropertyIdentity;
use Pest\Formal\Witness\ReproducibilityMetadata;
use Pest\Formal\Witness\Witness;

/**
 * Deterministic bounded search over a finite assignment domain.
 *
 * It is deliberately not a proof engine: exhausting the bounds or the
 * assignment budget returns `unknown`, never `proven`.
  * @api
  */
final readonly class BoundedCounterexampleSearch
{
    public const string GENERATOR = 'bounded-search-v1';

    public function __construct(
        private DeclaredSemantics $semantics = new DeclaredSemantics,
    ) {}

    public function search(PropertySpecification $property, SearchLimits $limits): SearchResult
    {
        $identity = null;
        $enumDomains = [];

        try {
            $identity = PropertyIdentity::fromSpecification($property);
            $environment = $property->environment();
            $assumptionType = $environment->check($property->assumption);
            $conclusionType = $environment->check($property->conclusion);

            if ($assumptionType !== ExpressionType::Boolean || $conclusionType !== ExpressionType::Boolean) {
                throw new InvalidArgumentException('Property assumption and conclusion must be Boolean expressions.');
            }

            foreach ($property->bindings as $binding) {
                if ($binding->type !== ExpressionType::Enum) {
                    continue;
                }

                $enumClass = $binding->enumClass;

                if (! is_string($enumClass) || ! enum_exists($enumClass)) {
                    throw new InvalidArgumentException("Enum variable {$binding->name} references an unknown enum class.");
                }

                FiniteEnum::fromClass($enumClass);
                $cases = $enumClass::cases();

                if ($cases === []) {
                    throw new InvalidArgumentException(
                        "Enum variable {$binding->name} of {$enumClass} has no cases; empty finite enum domains are unsupported by bounded search.",
                    );
                }

                $enumDomains[$binding->name] = array_values($cases);
            }
        } catch (InvalidArgumentException $exception) {
            return new SearchResult(
                outcome: VerificationOutcome::invalidSpecification($identity, $exception->getMessage()),
                generator: self::GENERATOR,
                limits: $limits,
                stopReason: 'invalid_specification',
            );
        }

        $bindings = $property->bindings;
        $bindingCount = count($bindings);
        $current = [];
        $examined = 0;
        $budgetExhausted = false;
        $timedOut = false;
        $found = null;
        $started = microtime(true);

        $walk = function (int $index) use (
            &$walk,
            &$current,
            &$examined,
            &$budgetExhausted,
            &$timedOut,
            &$found,
            $bindings,
            $bindingCount,
            $property,
            $limits,
            $started,
            $enumDomains,
        ): bool {
            if ($found !== null || $budgetExhausted || $timedOut) {
                return true;
            }

            if ($limits->timeoutSeconds !== null && microtime(true) - $started > $limits->timeoutSeconds) {
                $timedOut = true;

                return true;
            }

            if ($index === $bindingCount) {
                if ($examined >= $limits->maxAssignments) {
                    $budgetExhausted = true;

                    return true;
                }

                $examined++;
                $replay = $this->semantics->tryReplay($property, $current);

                if ($replay->isModelViolation()) {
                    $found = $current;

                    return true;
                }

                return false;
            }

            $binding = $bindings[$index];

            if ($binding->type === ExpressionType::Boolean) {
                foreach ([false, true] as $value) {
                    $current[$binding->name] = $value;

                    if ($walk($index + 1)) {
                        unset($current[$binding->name]);

                        return true;
                    }
                }

                unset($current[$binding->name]);

                return false;
            }

            if ($binding->type === ExpressionType::Enum) {
                foreach ($enumDomains[$binding->name] as $value) {
                    $current[$binding->name] = $value;

                    if ($walk($index + 1)) {
                        unset($current[$binding->name]);

                        return true;
                    }
                }

                unset($current[$binding->name]);

                return false;
            }

            $value = $limits->integerMin;

            while (true) {
                $current[$binding->name] = $value;

                if ($walk($index + 1)) {
                    unset($current[$binding->name]);

                    return true;
                }

                if ($value === $limits->integerMax) {
                    break;
                }

                $value++;
            }

            unset($current[$binding->name]);

            return false;
        };

        try {
            $walk(0);
        } catch (InvalidArgumentException $exception) {
            return new SearchResult(
                outcome: VerificationOutcome::invalidSpecification($identity, $exception->getMessage()),
                generator: self::GENERATOR,
                limits: $limits,
                examined: $examined,
                stopReason: 'invalid_specification',
            );
        }

        $details = [
            'examined' => $examined,
            'limits' => $limits->toArray(),
        ];

        if ($found !== null) {
            $witness = Witness::forProperty(
                $property,
                $found,
                new ReproducibilityMetadata(
                    generator: self::GENERATOR,
                    targetPlatform: PhpTargetPlatform::TARGET,
                    solverVersion: null,
                    seed: null,
                    options: [
                        'integerMin' => $limits->integerMin,
                        'integerMax' => $limits->integerMax,
                        'maxAssignments' => $limits->maxAssignments,
                    ],
                ),
            );

            return new SearchResult(
                outcome: VerificationOutcome::refuted(
                    $property,
                    $witness,
                    "Bounded search found a witness after examining {$examined} assignment(s).",
                    $details,
                ),
                generator: self::GENERATOR,
                limits: $limits,
                examined: $examined,
                stopReason: 'violation',
            );
        }

        if ($timedOut) {
            return new SearchResult(
                outcome: VerificationOutcome::timeout(
                    $property,
                    "Bounded search timed out after examining {$examined} assignment(s); no proof or refutation was established.",
                    $details,
                ),
                generator: self::GENERATOR,
                limits: $limits,
                examined: $examined,
                stopReason: 'timeout',
            );
        }

        if ($budgetExhausted) {
            return new SearchResult(
                outcome: VerificationOutcome::unknown(
                    $property,
                    "Bounded search exhausted its maxAssignments budget after {$examined} assignment(s); no proof or refutation was established.",
                    $details,
                ),
                generator: self::GENERATOR,
                limits: $limits,
                examined: $examined,
                budgetExhausted: true,
                stopReason: 'budget_exhausted',
            );
        }

        return new SearchResult(
            outcome: VerificationOutcome::unknown(
                $property,
                "Bounded search exhausted the finite domain after {$examined} assignment(s) without finding a violation; finite search is not a proof.",
                $details,
            ),
            generator: self::GENERATOR,
            limits: $limits,
            examined: $examined,
            boundsExhausted: true,
            stopReason: 'bounds_exhausted',
        );
    }
}
