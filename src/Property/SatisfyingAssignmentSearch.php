<?php

declare(strict_types=1);

namespace Pest\Formal\Property;

use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Domain\EnumValue;
use Pest\Formal\Domain\FiniteEnum;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\BinaryOperator;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\IntegerLiteral;
use Pest\Formal\Expression\MatchExpression;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Expression\VariableReference;
use Pest\Formal\Semantics\DeclaredSemantics;

/**
 * Bounded concrete search for one assignment satisfying a property's
 * assumptions. A supplied assignment and every discovered assignment are
 * rechecked independently by DeclaredSemantics before they can establish
 * satisfiability. Exhausting the deterministic candidate set or budget returns
 * null, never unsatisfiability.
 *
 * The search derives integer variables defined by linear equalities (for
 * example `gross === net + 30 + 7`) from the remaining variables, then visits
 * candidate tuples in a balanced deterministic order: synchronized candidate
 * ranks, single-variable sweeps, and finally diagonal tuples ordered by total
 * candidate rank. This avoids holding early variables at one value until the
 * assignment budget is exhausted.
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
        $supplied = $property->satisfyingAssignment;

        if ($supplied !== null) {
            $replay = $this->semantics->tryReplay($property, $supplied);

            if ($replay->error === null && $replay->assumptionSatisfied) {
                return $supplied;
            }
        }

        if ($maxAssignments <= 0) {
            return null;
        }

        if ($property->bindings === []) {
            return $this->checkEmptyBindings($property);
        }

        $literals = [];
        $this->collectIntegerLiterals($property->assumption, $literals);
        $definitions = $this->deriveDefinitions($property->assumption, $property->bindings);
        $derived = [];

        foreach ($definitions as $definition) {
            $derived[$definition['target']] = true;
        }

        $candidates = [];
        $positions = [];
        $order = [];

        foreach ($property->bindings as $index => $binding) {
            if (isset($derived[$binding->name])) {
                continue;
            }

            $values = $this->candidatesFor($binding, $literals);

            if ($values === []) {
                return null;
            }

            $candidates[$binding->name] = $values;
            $positions[$binding->name] = $index;
            $order[] = $binding->name;
        }

        usort($order, static function (string $left, string $right) use ($candidates, $positions): int {
            $count = count($candidates[$left]) <=> count($candidates[$right]);

            return $count !== 0 ? $count : $positions[$left] <=> $positions[$right];
        });

        $examined = 0;

        if ($order === []) {
            return $this->evaluateTuple($property, [], [], [], $definitions, $examined);
        }

        $counts = [];

        foreach ($order as $name) {
            $counts[] = count($candidates[$name]);
        }

        /** @var array<string, true> $visited */
        $visited = [];

        $maxLevel = max($counts);

        for ($level = 0; $level < $maxLevel; $level++) {
            if ($examined >= $maxAssignments) {
                return null;
            }

            $indices = [];

            foreach ($order as $depth => $name) {
                $indices[$name] = min($level, $counts[$depth] - 1);
            }

            $key = $this->tupleKey($order, $indices);

            if (isset($visited[$key])) {
                continue;
            }

            $visited[$key] = true;
            $found = $this->evaluateTuple($property, $order, $indices, $candidates, $definitions, $examined);

            if ($found !== null) {
                return $found;
            }
        }

        $baseline = array_fill_keys($order, 0);

        foreach ($order as $name) {
            for ($index = 1, $count = count($candidates[$name]); $index < $count; $index++) {
                if ($examined >= $maxAssignments) {
                    return null;
                }

                $indices = $baseline;
                $indices[$name] = $index;
                $key = $this->tupleKey($order, $indices);

                if (isset($visited[$key])) {
                    continue;
                }

                $visited[$key] = true;
                $found = $this->evaluateTuple($property, $order, $indices, $candidates, $definitions, $examined);

                if ($found !== null) {
                    return $found;
                }
            }
        }

        $reversedSuffixMax = [0];
        $runningMaximum = 0;

        for ($depth = count($order) - 1; $depth >= 0; $depth--) {
            $runningMaximum += $counts[$depth] - 1;
            $reversedSuffixMax[] = $runningMaximum;
        }

        $suffixMax = array_reverse($reversedSuffixMax);

        for ($sum = 0; $sum <= $suffixMax[0]; $sum++) {
            if ($examined >= $maxAssignments) {
                return null;
            }

            foreach ($this->diagonalTuples($order, $counts, $suffixMax, 0, $sum, []) as $indices) {
                if ($examined >= $maxAssignments) {
                    return null;
                }

                $key = $this->tupleKey($order, $indices);

                if (isset($visited[$key])) {
                    continue;
                }

                $visited[$key] = true;
                $found = $this->evaluateTuple($property, $order, $indices, $candidates, $definitions, $examined);

                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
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
     * @param  list<string>  $order
     * @param  array<string, int>  $indices
     * @param  array<string, list<BigInteger|bool|EnumValue>>  $candidates
     * @param  list<array{target: string, constant: BigInteger, coefficients: array<string, BigInteger>}>  $definitions
     * @return array<string, mixed>|null
     */
    private function evaluateTuple(
        PropertySpecification $property,
        array $order,
        array $indices,
        array $candidates,
        array $definitions,
        int &$examined,
    ): ?array {
        $assignment = [];

        foreach ($order as $name) {
            $assignment[$name] = $candidates[$name][$indices[$name]];
        }

        foreach ($definitions as $definition) {
            $target = $definition['target'];
            $targetCoefficient = $definition['coefficients'][$target] ?? null;

            if ($targetCoefficient === null) {
                return null;
            }

            $sum = $definition['constant'];

            foreach ($definition['coefficients'] as $name => $coefficient) {
                if ($name === $target) {
                    continue;
                }

                $value = $assignment[$name] ?? null;

                if (! $value instanceof BigInteger) {
                    return null;
                }

                $sum = $sum->add($coefficient->multiply($value));
            }

            if ($targetCoefficient->equals(BigInteger::fromInt(1))) {
                $value = $sum->negate();
            } elseif ($targetCoefficient->equals(BigInteger::fromInt(-1))) {
                $value = $sum;
            } else {
                return null;
            }

            $assignment[$target] = $value;
        }

        $examined++;
        $replay = $this->semantics->tryReplay($property, $assignment);

        if ($replay->error === null && $replay->assumptionSatisfied) {
            return $assignment;
        }

        return null;
    }

    /**
     * @param  list<string>  $order
     * @param  array<string, int>  $indices
     */
    private function tupleKey(array $order, array $indices): string
    {
        $parts = [];

        foreach ($order as $name) {
            $parts[] = (string) $indices[$name];
        }

        return implode(',', $parts);
    }

    /**
     * Generates tuples of candidate indices whose sum is the given remaining
     * total, in deterministic order.
     *
     * @param  list<string>  $order
     * @param  list<int>  $counts
     * @param  list<int>  $suffixMax
     * @param  array<string, int>  $indices
     * @return \Generator<int, array<string, int>>
     */
    private function diagonalTuples(
        array $order,
        array $counts,
        array $suffixMax,
        int $depth,
        int $remaining,
        array $indices,
    ): \Generator {
        if ($depth === count($order)) {
            if ($remaining === 0) {
                yield $indices;
            }

            return;
        }

        $name = $order[$depth];
        $minimum = max(0, $remaining - $suffixMax[$depth + 1]);
        $maximum = min($counts[$depth] - 1, $remaining);

        for ($index = $minimum; $index <= $maximum; $index++) {
            $indices[$name] = $index;

            yield from $this->diagonalTuples(
                $order,
                $counts,
                $suffixMax,
                $depth + 1,
                $remaining - $index,
                $indices,
            );
        }
    }

    /**
     * @param  list<VariableBinding>  $bindings
     * @return list<array{target: string, constant: BigInteger, coefficients: array<string, BigInteger>}>
     */
    private function deriveDefinitions(Expression $assumption, array $bindings): array
    {
        $bindingMap = [];

        foreach ($bindings as $binding) {
            $bindingMap[$binding->name] = $binding;
        }

        $constraints = [];
        $this->collectConjuncts($assumption, $constraints);
        $candidates = [];

        foreach ($constraints as $constraint) {
            if (! $constraint instanceof BinaryExpression || $constraint->operator !== BinaryOperator::Equal) {
                continue;
            }

            if ($constraint->left->type() !== ExpressionType::Integer
                || $constraint->right->type() !== ExpressionType::Integer) {
                continue;
            }

            $leftForm = $this->linearForm($constraint->left, $bindingMap);
            $rightForm = $this->linearForm($constraint->right, $bindingMap);

            if ($leftForm === null || $rightForm === null) {
                continue;
            }

            $form = $this->subtractLinear($leftForm, $rightForm);
            $target = $this->chooseTarget($constraint, $form, $bindings);

            if ($target === null || isset($candidates[$target])) {
                continue;
            }

            $candidates[$target] = [
                'target' => $target,
                'constant' => $form['constant'],
                'coefficients' => $form['coefficients'],
            ];
        }

        $remaining = $candidates;
        $ordered = [];

        while ($remaining !== []) {
            $selected = null;

            foreach ($remaining as $target => $definition) {
                $blocked = false;

                foreach ($definition['coefficients'] as $name => $coefficient) {
                    if ($name !== $target && isset($remaining[$name])) {
                        $blocked = true;

                        break;
                    }
                }

                if (! $blocked) {
                    $selected = $target;

                    break;
                }
            }

            if ($selected === null) {
                break;
            }

            $ordered[] = $remaining[$selected];
            unset($remaining[$selected]);
        }

        return $ordered;
    }

    /**
     * @param  list<Expression>  $constraints
     */
    private function collectConjuncts(Expression $expression, array &$constraints): void
    {
        if ($expression instanceof BinaryExpression && $expression->operator === BinaryOperator::And) {
            $this->collectConjuncts($expression->left, $constraints);
            $this->collectConjuncts($expression->right, $constraints);

            return;
        }

        $constraints[] = $expression;
    }

    /**
     * @param  array<string, VariableBinding>  $bindings
     * @return array{constant: BigInteger, coefficients: array<string, BigInteger>}|null
     */
    private function linearForm(Expression $expression, array $bindings): ?array
    {
        if ($expression instanceof IntegerLiteral) {
            return [
                'constant' => BigInteger::fromInt($expression->value),
                'coefficients' => [],
            ];
        }

        if ($expression instanceof VariableReference) {
            if ($expression->type !== ExpressionType::Integer) {
                return null;
            }

            $binding = $bindings[$expression->name] ?? null;

            if ($binding === null || $binding->type !== ExpressionType::Integer) {
                return null;
            }

            return [
                'constant' => BigInteger::zero(),
                'coefficients' => [$expression->name => BigInteger::fromInt(1)],
            ];
        }

        if (! $expression instanceof BinaryExpression
            || ($expression->operator !== BinaryOperator::Add && $expression->operator !== BinaryOperator::Subtract)) {
            return null;
        }

        $left = $this->linearForm($expression->left, $bindings);
        $right = $this->linearForm($expression->right, $bindings);

        if ($left === null || $right === null) {
            return null;
        }

        return $expression->operator === BinaryOperator::Add
            ? $this->addLinear($left, $right)
            : $this->subtractLinear($left, $right);
    }

    /**
     * @param  array{constant: BigInteger, coefficients: array<string, BigInteger>}  $left
     * @param  array{constant: BigInteger, coefficients: array<string, BigInteger>}  $right
     * @return array{constant: BigInteger, coefficients: array<string, BigInteger>}
     */
    private function addLinear(array $left, array $right): array
    {
        return [
            'constant' => $left['constant']->add($right['constant']),
            'coefficients' => $this->combineCoefficients($left['coefficients'], $right['coefficients'], false),
        ];
    }

    /**
     * @param  array{constant: BigInteger, coefficients: array<string, BigInteger>}  $left
     * @param  array{constant: BigInteger, coefficients: array<string, BigInteger>}  $right
     * @return array{constant: BigInteger, coefficients: array<string, BigInteger>}
     */
    private function subtractLinear(array $left, array $right): array
    {
        return [
            'constant' => $left['constant']->subtract($right['constant']),
            'coefficients' => $this->combineCoefficients($left['coefficients'], $right['coefficients'], true),
        ];
    }

    /**
     * @param  array<string, BigInteger>  $left
     * @param  array<string, BigInteger>  $right
     * @return array<string, BigInteger>
     */
    private function combineCoefficients(array $left, array $right, bool $subtract): array
    {
        $combined = $left;

        foreach ($right as $name => $coefficient) {
            $term = $subtract ? $coefficient->negate() : $coefficient;
            $existing = $combined[$name] ?? null;
            $sum = $existing === null ? $term : $existing->add($term);

            if ($sum->isZero()) {
                unset($combined[$name]);
            } else {
                $combined[$name] = $sum;
            }
        }

        return $combined;
    }

    /**
     * @param  array{constant: BigInteger, coefficients: array<string, BigInteger>}  $form
     * @param  list<VariableBinding>  $bindings
     */
    private function chooseTarget(BinaryExpression $constraint, array $form, array $bindings): ?string
    {
        $coefficients = $form['coefficients'];
        $unitCoefficient = static function (string $name) use ($coefficients): bool {
            $coefficient = $coefficients[$name] ?? null;

            return $coefficient !== null
                && ($coefficient->equals(BigInteger::fromInt(1)) || $coefficient->equals(BigInteger::fromInt(-1)));
        };

        if ($constraint->left instanceof VariableReference
            && $unitCoefficient($constraint->left->name)
            && ! $this->referencesVariable($constraint->right, $constraint->left->name)) {
            return $constraint->left->name;
        }

        if ($constraint->right instanceof VariableReference
            && $unitCoefficient($constraint->right->name)
            && ! $this->referencesVariable($constraint->left, $constraint->right->name)) {
            return $constraint->right->name;
        }

        $chosen = null;

        foreach ($bindings as $binding) {
            if ($unitCoefficient($binding->name)) {
                $chosen = $binding->name;
            }
        }

        return $chosen;
    }

    private function referencesVariable(Expression $expression, string $name): bool
    {
        if ($expression instanceof VariableReference) {
            return $expression->name === $name;
        }

        if ($expression instanceof BinaryExpression) {
            return $this->referencesVariable($expression->left, $name)
                || $this->referencesVariable($expression->right, $name);
        }

        if ($expression instanceof MatchExpression) {
            if ($this->referencesVariable($expression->subject, $name)) {
                return true;
            }

            foreach ($expression->arms as $arm) {
                if ($this->referencesVariable($arm->result, $name)) {
                    return true;
                }
            }
        }

        return false;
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
