<?php

declare(strict_types=1);

namespace Pest\Formal\Replay;

use Closure;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Domain\EnumValue;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Semantics\DeclaredSemantics;
use Throwable;

/**
 * Replays a candidate assignment against both the declared semantics and an
 * optional PHP predicate. The declared semantics is always rechecked first:
 * a stale or non-refuting candidate is a model failure, never a refutation.
  * @api
  */
final readonly class PhpReplay
{
    public function __construct(
        private DeclaredSemantics $semantics = new DeclaredSemantics(),
    ) {}

    /**
     * @param  array<string, mixed>  $assignments
     */
    public function replay(
        PropertySpecification $property,
        array $assignments,
        ?Closure $phpPredicate = null,
    ): ReplayReport {
        $modelReplay = $this->semantics->tryReplay($property, $assignments);
        $printableAssignments = $this->printable($assignments);

        if ($modelReplay->error !== null) {
            return new ReplayReport(
                classification: ReplayClassification::ModelFailure,
                assignments: $printableAssignments,
                modelReplay: $modelReplay,
                message: 'Candidate could not be replayed against the declared semantics: ' . $modelReplay->error,
            );
        }

        if (! $modelReplay->isModelViolation()) {
            return new ReplayReport(
                classification: ReplayClassification::ModelFailure,
                assignments: $printableAssignments,
                modelReplay: $modelReplay,
                message: 'Candidate does not satisfy the assumptions and violate the conclusion in the declared semantics.',
            );
        }

        if ($phpPredicate === null) {
            return new ReplayReport(
                classification: ReplayClassification::ModelViolation,
                assignments: $printableAssignments,
                modelReplay: $modelReplay,
                message: 'Declared semantics replay confirmed the model violation.',
            );
        }

        try {
            $normalized = $this->semantics->normalizeAssignments($property, $assignments);
            $arguments = [];

            foreach ($property->bindings as $binding) {
                $value = $normalized[$binding->name];

                if ($binding->type === ExpressionType::Integer) {
                    if (! $value instanceof BigInteger) {
                        throw new \InvalidArgumentException("Assignment {$binding->name} is not an integer.");
                    }

                    $arguments[] = $value->toInt($binding->name);
                } elseif ($binding->type === ExpressionType::Enum) {
                    if (! $value instanceof EnumValue) {
                        throw new \InvalidArgumentException("Assignment {$binding->name} is not an enum case.");
                    }

                    $arguments[] = $this->phpEnumCase($value, $binding->name);
                } else {
                    $arguments[] = $value;
                }
            }

            $result = $phpPredicate(...$arguments);
        } catch (Throwable $exception) {
            $error = $exception::class . ': ' . $exception->getMessage();

            return new ReplayReport(
                classification: ReplayClassification::PhpFailure,
                assignments: $printableAssignments,
                modelReplay: $modelReplay,
                phpError: $error,
                message: 'PHP replay failed while the declared model semantics still shows a violation.',
            );
        }

        if (! is_bool($result)) {
            $error = 'PHP predicate returned ' . get_debug_type($result) . ' instead of bool.';

            return new ReplayReport(
                classification: ReplayClassification::PhpFailure,
                assignments: $printableAssignments,
                modelReplay: $modelReplay,
                phpError: $error,
                message: 'PHP replay returned an invalid result type.',
            );
        }

        if ($result) {
            return new ReplayReport(
                classification: ReplayClassification::PhpDivergence,
                assignments: $printableAssignments,
                modelReplay: $modelReplay,
                phpValue: true,
                message: 'The declared semantics violates the property, but the PHP predicate accepts this input: PHP diverges from the model.',
            );
        }

        return new ReplayReport(
            classification: ReplayClassification::ModelViolation,
            assignments: $printableAssignments,
            modelReplay: $modelReplay,
            phpValue: false,
            message: 'Both declared semantics replay and PHP replay agree that the property is violated.',
        );
    }

    /**
     * @param  array<string, mixed>  $assignments
     * @return array<string, int|bool|string>
     */
    private function printable(array $assignments): array
    {
        $printable = [];

        foreach ($assignments as $name => $value) {
            if (is_bool($value) || is_int($value) || is_string($value)) {
                $printable[$name] = $value;
            } elseif ($value instanceof BigInteger) {
                $printable[$name] = $value->toDecimal();
            } elseif ($value instanceof EnumValue) {
                $printable[$name] = $value->describe();
            } elseif ($value instanceof \UnitEnum) {
                $printable[$name] = $value::class . '::' . $value->name;
            } else {
                $printable[$name] = get_debug_type($value);
            }
        }

        return $printable;
    }

    private function phpEnumCase(EnumValue $value, string $variable): \UnitEnum
    {
        $class = $value->enumClass;

        if (! enum_exists($class)) {
            throw new \InvalidArgumentException("Enum {$class} for assignment {$variable} is not loaded.");
        }

        foreach ($class::cases() as $case) {
            if ($case->name === $value->caseName) {
                return $case;
            }
        }

        throw new \InvalidArgumentException(
            "Enum case {$value->describe()} for assignment {$variable} is not loaded.",
        );
    }
}
