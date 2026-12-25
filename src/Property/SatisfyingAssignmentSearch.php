<?php

declare(strict_types=1);

namespace Pest\Formal\Property;

use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Domain\EnumValue;
use Pest\Formal\Domain\FiniteEnum;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\IntegerLiteral;
use Pest\Formal\Expression\MatchExpression;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Semantics\DeclaredSemantics;

/**
 * Bounded concrete search for one assignment satisfying a property's
 * assumptions. A found assignment is rechecked independently by
 * DeclaredSemantics before it can establish satisfiability. Exhausting the
 * deterministic candidate set or budget returns null, never unsatisfiability.
 *
 * @internal
 */
final readonly class SatisfyingAssignmentSearch
{
    private const int DEFAULT_MAX_ASSIGNMENTS = 20000;

    public function __construct(
        private DeclaredSemantics $semantics = new DeclaredSemantics,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function find(PropertySpecification $property, int $maxAssignments = self::DEFAULT_MAX_ASSIGNMENTS): ?array
    {
        if ($maxAssignments <= 0 || $property->bindings === []) {
            return $property->bindings === [] && $maxAssignments > 0
                ? $this->checkEmptyBindings($property)
                : null;
        }

        $literals = [];
        $this->collectIntegerLiterals($property->assumption, $literals);
        $candidates = [];

        foreach ($property->bindings as $index => $binding) {
            $values = $this->candidatesFor($binding, $literals);

            if ($values === []) {
                return null;
            }

            $candidates[$index] = $values;
        }

        $order = array_keys($property->bindings);
        usort($order, static function (int $left, int $right) use ($candidates): int {
            $count = count($candidates[$left]) <=> count($candidates[$right]);

            return $count !== 0 ? $count : $left <=> $right;
        });

        $assignment = [];
        $examined = 0;
        $found = null;
        $bindings = $property->bindings;

        $walk = function (int $depth) use (
            &$walk,
            &$assignment,
            &$examined,
            &$found,
            $order,
            $candidates,
            $bindings,
            $property,
            $maxAssignments,
        ): bool {
            if ($found !== null || $examined >= $maxAssignments) {
                return true;
            }

            if ($depth === count($order)) {
                $examined++;
                $replay = $this->semantics->tryReplay($property, $assignment);

                if ($replay->error === null && $replay->assumptionSatisfied) {
                    $found = $assignment;

                    return true;
                }

                return $examined >= $maxAssignments;
            }

            $index = $order[$depth];
            $name = $bindings[$index]->name;

            foreach ($candidates[$index] as $value) {
                $assignment[$name] = $value;

                if ($walk($depth + 1)) {
                    unset($assignment[$name]);

                    return true;
                }
            }

            unset($assignment[$name]);

            return false;
        };

        $walk(0);

        if ($found === null) {
            return null;
        }

        $replay = $this->semantics->tryReplay($property, $found);

        if ($replay->error !== null || ! $replay->assumptionSatisfied) {
            return null;
        }

        return $found;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function checkEmptyBindings(PropertySpecification $property): ?array
    {
        $replay = $this->semantics->tryReplay($property, []);

        return $replay->error === null && $replay->assumptionSatisfied ? [] : null;
    }

    /**
     * @param  list<BigInteger>  $literals
     * @return list<BigInteger|bool|EnumValue>
     */
    private function candidatesFor(VariableBinding $binding, array $literals): array
    {
        if ($binding->type === ExpressionType::Boolean) {
            return [false, true];
        }

        if ($binding->type === ExpressionType::Enum) {
            $values = [];

            foreach (FiniteEnum::fromClass((string) $binding->enumClass)->caseNames() as $case) {
                $values[] = new EnumValue((string) $binding->enumClass, $case);
            }

            return $values;
        }

        $ordered = [];

        foreach (['0', '1', '-1', '2', '-2', '3', '-3', '4', '-4', '5', '-5', '6', '-6', '7', '-7', '8', '-8'] as $base) {
            $ordered[] = BigInteger::fromDecimal($base);
        }

        $divisors = [
            BigInteger::fromInt(2),
            BigInteger::fromInt(3),
            BigInteger::fromInt(4),
            BigInteger::fromInt(5),
        ];

        foreach ($literals as $literal) {
            $candidates = [
                $literal,
                $literal->add(BigInteger::fromInt(1)),
                $literal->subtract(BigInteger::fromInt(1)),
                $literal->negate(),
                $literal->truncatedQuotient(BigInteger::fromInt(2)),
            ];

            foreach ($divisors as $divisor) {
                $candidates[] = $literal->truncatedQuotient($divisor);
            }

            foreach ($candidates as $candidate) {
                $ordered[] = $candidate;
            }
        }

        $values = [];
        $seen = [];

        foreach ($ordered as $candidate) {
            $key = $candidate->toDecimal();

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $values[] = $candidate;
        }

        return $values;
    }

    /**
     * @param  list<BigInteger>  $literals
     */
    private function collectIntegerLiterals(Expression $expression, array &$literals): void
    {
        if ($expression instanceof IntegerLiteral) {
            $literals[] = BigInteger::fromInt($expression->value);

            return;
        }

        if ($expression instanceof BinaryExpression) {
            $this->collectIntegerLiterals($expression->left, $literals);
            $this->collectIntegerLiterals($expression->right, $literals);

            return;
        }

        if ($expression instanceof MatchExpression) {
            $this->collectIntegerLiterals($expression->subject, $literals);

            foreach ($expression->arms as $arm) {
                $this->collectIntegerLiterals($arm->result, $literals);
            }
        }
    }
}
