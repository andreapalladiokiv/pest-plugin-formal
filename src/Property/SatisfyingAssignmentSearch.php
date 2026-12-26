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
 * example `gross === net + 30 + 7`) from the remaining variables, propagates
 * sound lower/upper bounds through chains of linear inequalities, then visits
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
        private DeclaredSemantics $semantics = new DeclaredSemantics(),
    ) {}

    /**
     * Validates an explicit assigned candidate when present. A valid
     * assignment is returned as null; an invalid or non-satisfying one returns
     * a fail-closed diagnostic naming the assignment and the reason.
     */
    /**
     * Propagates sound finite integer bounds described by linear constraints
     * in the property assumption. Returns null when any integer binding is
     * unbounded or outside PHP int range. @internal
     *
     * @return array<string, array{lower: int, upper: int}>|null
     */
    public function finiteIntegerBounds(PropertySpecification $property): ?array
    {
        if ($property->bindings === []) {
            return [];
        }

        $constraints = $this->linearConstraints($property->assumption, $property->bindings);
        $bounds = $this->propagateBounds($property->bindings, $constraints);

        if ($bounds['inconsistent']) {
            return null;
        }

        $result = [];

        foreach ($property->bindings as $binding) {
            if ($binding->type !== ExpressionType::Integer) {
                continue;
            }

            $lower = $bounds['lower'][$binding->name] ?? null;
            $upper = $bounds['upper'][$binding->name] ?? null;

            if ($lower === null || $upper === null) {
                return null;
            }

            try {
                $low = $lower->toInt();
                $high = $upper->toInt();
            } catch (\InvalidArgumentException) {
                return null;
            }

            if ($low > $high) {
                return null;
            }

            $result[$binding->name] = ['lower' => $low, 'upper' => $high];
        }

        return $result;
    }

    public function validateSuppliedAssignment(PropertySpecification $property): ?string
    {
        $supplied = $property->satisfyingAssignment;

        if ($supplied === null) {
            return null;
        }

        /** @var array<array-key, mixed> $rawAssignment */
        $rawAssignment = $supplied;

        if (! $this->hasOnlyStringKeys($rawAssignment)) {
            return sprintf(
                'Supplied satisfying assignment %s for property "%s" is invalid: assignment values must be keyed by variable name.',
                $this->describeAssignment($rawAssignment),
                $property->name,
            );
        }

        $replay = $this->semantics->tryReplay($property, $supplied);

        if ($replay->error !== null) {
            return sprintf(
                'Supplied satisfying assignment %s for property "%s" is invalid: %s',
                $this->describeAssignment($supplied),
                $property->name,
                $replay->error,
            );
        }

        if (! $replay->assumptionSatisfied) {
            return sprintf(
                'Supplied satisfying assignment %s for property "%s" is invalid: the assignment does not satisfy the assumptions under DeclaredSemantics.',
                $this->describeAssignment($supplied),
                $property->name,
            );
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(PropertySpecification $property, int $maxAssignments = self::DEFAULT_MAX_ASSIGNMENTS): ?array
    {
        $results = $this->search($property, $maxAssignments, 1);

        return $results[0] ?? null;
    }

    /**
     * Deterministically finds up to `$limit` distinct assignments satisfying
     * the property assumptions, using the same bounded search order as find().
     *
     * @return list<array<string, mixed>>
     */
    public function findAll(
        PropertySpecification $property,
        int $limit = 32,
        int $maxAssignments = self::DEFAULT_MAX_ASSIGNMENTS,
    ): array {
        if ($limit < 1) {
            return [];
        }

        return $this->search($property, $maxAssignments, $limit);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function search(PropertySpecification $property, int $maxAssignments, int $limit): array
    {
        $supplied = $property->satisfyingAssignment;

        if ($supplied !== null) {
            return $this->validateSuppliedAssignment($property) === null ? [$supplied] : [];
        }

        if ($maxAssignments <= 0) {
            return [];
        }

        if ($property->bindings === []) {
            $empty = $this->checkEmptyBindings($property);

            return $empty === null ? [] : [$empty];
        }

        $literals = [];
        $this->collectIntegerLiterals($property->assumption, $literals);
        $constraints = $this->linearConstraints($property->assumption, $property->bindings);
        $bounds = $this->propagateBounds($property->bindings, $constraints);

        if ($bounds['inconsistent']) {
            return [];
        }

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

            $values = $this->candidatesFor(
                $binding,
                $literals,
                $bounds['lower'][$binding->name] ?? null,
                $bounds['upper'][$binding->name] ?? null,
            );

            if ($values === []) {
                return [];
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
        $results = [];

        if ($order === []) {
            $found = $this->evaluateTuple($property, [], [], [], $definitions, $constraints, $examined);

            return $found === null ? [] : [$found];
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
                return $results;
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
            $found = $this->evaluateTuple($property, $order, $indices, $candidates, $definitions, $constraints, $examined);

            if ($found !== null) {
                $results[] = $found;

                if (count($results) >= $limit) {
                    return $results;
                }
            }
        }

        $baseline = array_fill_keys($order, 0);

        foreach ($order as $name) {
            for ($index = 1, $count = count($candidates[$name]); $index < $count; $index++) {
                if ($examined >= $maxAssignments) {
                    return $results;
                }

                $indices = $baseline;
                $indices[$name] = $index;
                $key = $this->tupleKey($order, $indices);

                if (isset($visited[$key])) {
                    continue;
                }

                $visited[$key] = true;
                $found = $this->evaluateTuple($property, $order, $indices, $candidates, $definitions, $constraints, $examined);

                if ($found !== null) {
                    $results[] = $found;

                    if (count($results) >= $limit) {
                        return $results;
                    }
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
                return $results;
            }

            foreach ($this->diagonalTuples($order, $counts, $suffixMax, 0, $sum, []) as $indices) {
                if ($examined >= $maxAssignments) {
                    return $results;
                }

                $key = $this->tupleKey($order, $indices);

                if (isset($visited[$key])) {
                    continue;
                }

                $visited[$key] = true;
                $found = $this->evaluateTuple($property, $order, $indices, $candidates, $definitions, $constraints, $examined);

                if ($found !== null) {
                    $results[] = $found;

                    if (count($results) >= $limit) {
                        return $results;
                    }
                }
            }
        }

        return $results;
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
     * @param  list<array{coefficients: array<string, BigInteger>, bound: BigInteger}>  $constraints
     * @return array<string, mixed>|null
     */
    private function evaluateTuple(
        PropertySpecification $property,
        array $order,
        array $indices,
        array $candidates,
        array $definitions,
        array $constraints,
        int &$examined,
    ): ?array {
        $examined++;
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

        if (! $this->satisfiesLinearConstraints($constraints, $assignment)) {
            return null;
        }

        $replay = $this->semantics->tryReplay($property, $assignment);

        if ($replay->error === null && $replay->assumptionSatisfied) {
            return $assignment;
        }

        return null;
    }

    /**
     * Sound necessary condition used only to prune candidate tuples before the
     * authoritative DeclaredSemantics recheck. Every constraint is a conjunct
     * of the assumption in canonical `Σ coefficient * variable <= bound` form.
     *
     * @param  list<array{coefficients: array<string, BigInteger>, bound: BigInteger}>  $constraints
     * @param  array<string, mixed>  $assignment
     */
    private function satisfiesLinearConstraints(array $constraints, array $assignment): bool
    {
        foreach ($constraints as $constraint) {
            $sum = BigInteger::zero();

            foreach ($constraint['coefficients'] as $name => $coefficient) {
                $value = $assignment[$name] ?? null;

                if (! $value instanceof BigInteger) {
                    return false;
                }

                $sum = $sum->add($coefficient->multiply($value));
            }

            if ($sum->compareTo($constraint['bound']) > 0) {
                return false;
            }
        }

        return true;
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
     * Extracts integer linear conjuncts of the assumption, normalized to
     * `sum(coefficient * variable) <= bound`. Non-linear conjuncts are ignored.
     *
     * @param  list<VariableBinding>  $bindings
     * @return list<array{coefficients: array<string, BigInteger>, bound: BigInteger}>
     */
    private function linearConstraints(Expression $assumption, array $bindings): array
    {
        $bindingMap = [];

        foreach ($bindings as $binding) {
            $bindingMap[$binding->name] = $binding;
        }

        $conjuncts = [];
        $this->collectConjuncts($assumption, $conjuncts);
        $constraints = [];
        $one = BigInteger::fromInt(1);

        foreach ($conjuncts as $conjunct) {
            if (! $conjunct instanceof BinaryExpression) {
                continue;
            }

            if ($conjunct->operator !== BinaryOperator::LessThan
                && $conjunct->operator !== BinaryOperator::LessOrEqual
                && $conjunct->operator !== BinaryOperator::GreaterThan
                && $conjunct->operator !== BinaryOperator::GreaterOrEqual
                && $conjunct->operator !== BinaryOperator::Equal) {
                continue;
            }

            if ($conjunct->left->type() !== ExpressionType::Integer
                || $conjunct->right->type() !== ExpressionType::Integer) {
                continue;
            }

            $left = $this->linearForm($conjunct->left, $bindingMap);
            $right = $this->linearForm($conjunct->right, $bindingMap);

            if ($left === null || $right === null) {
                continue;
            }

            $form = $this->subtractLinear($left, $right);
            $constant = $form['constant'];
            $coefficients = $form['coefficients'];

            switch ($conjunct->operator) {
                case BinaryOperator::LessOrEqual:
                    $constraints[] = [
                        'coefficients' => $coefficients,
                        'bound' => $constant->negate(),
                    ];
                    break;
                case BinaryOperator::LessThan:
                    $constraints[] = [
                        'coefficients' => $coefficients,
                        'bound' => $constant->negate()->subtract($one),
                    ];
                    break;
                case BinaryOperator::GreaterOrEqual:
                    $constraints[] = [
                        'coefficients' => $this->negateCoefficients($coefficients),
                        'bound' => $constant,
                    ];
                    break;
                case BinaryOperator::GreaterThan:
                    $constraints[] = [
                        'coefficients' => $this->negateCoefficients($coefficients),
                        'bound' => $constant->subtract($one),
                    ];
                    break;
                case BinaryOperator::Equal:
                    $constraints[] = [
                        'coefficients' => $coefficients,
                        'bound' => $constant->negate(),
                    ];
                    $constraints[] = [
                        'coefficients' => $this->negateCoefficients($coefficients),
                        'bound' => $constant,
                    ];
                    break;
                default:
                    break;
            }
        }

        return $constraints;
    }

    /**
     * @param  array<string, BigInteger>  $coefficients
     * @return array<string, BigInteger>
     */
    private function negateCoefficients(array $coefficients): array
    {
        $negated = [];

        foreach ($coefficients as $name => $coefficient) {
            $negated[$name] = $coefficient->negate();
        }

        return $negated;
    }

    /**
     * Propagates integer lower and upper bounds implied by linear inequalities
     * through chains of variables and offsets. Bounds are only used to prune
     * and order candidates; accepted assignments are still rechecked by
     * DeclaredSemantics.
     *
     * @param  list<VariableBinding>  $bindings
     * @param  list<array{coefficients: array<string, BigInteger>, bound: BigInteger}>  $constraints
     * @return array{lower: array<string, BigInteger>, upper: array<string, BigInteger>, inconsistent: bool}
     */
    private function propagateBounds(array $bindings, array $constraints): array
    {
        $lower = [];
        $upper = [];
        $maxPasses = max(2, count($bindings) * 2 + 2);
        $changed = true;

        for ($pass = 0; $changed && $pass < $maxPasses; $pass++) {
            $changed = false;

            foreach ($constraints as $constraint) {
                if ($constraint['coefficients'] === []) {
                    if (BigInteger::zero()->compareTo($constraint['bound']) > 0) {
                        return ['lower' => $lower, 'upper' => $upper, 'inconsistent' => true];
                    }

                    continue;
                }

                foreach ($constraint['coefficients'] as $name => $coefficient) {
                    if ($coefficient->isZero()) {
                        continue;
                    }

                    $minOther = BigInteger::zero();
                    $available = true;

                    foreach ($constraint['coefficients'] as $other => $otherCoefficient) {
                        if ($other === $name || $otherCoefficient->isZero()) {
                            continue;
                        }

                        $bound = $otherCoefficient->sign() > 0
                            ? ($lower[$other] ?? null)
                            : ($upper[$other] ?? null);

                        if ($bound === null) {
                            $available = false;

                            break;
                        }

                        $minOther = $minOther->add($otherCoefficient->multiply($bound));
                    }

                    if (! $available) {
                        continue;
                    }

                    if ($coefficient->sign() > 0) {
                        $candidate = $this->floorDiv($constraint['bound']->subtract($minOther), $coefficient);
                        $current = $upper[$name] ?? null;

                        if ($current === null || $candidate->compareTo($current) < 0) {
                            $upper[$name] = $candidate;
                            $changed = true;
                        }
                    } else {
                        $candidate = $this->ceilDiv(
                            $minOther->subtract($constraint['bound']),
                            $coefficient->negate(),
                        );
                        $current = $lower[$name] ?? null;

                        if ($current === null || $candidate->compareTo($current) > 0) {
                            $lower[$name] = $candidate;
                            $changed = true;
                        }
                    }
                }
            }

            foreach ($bindings as $binding) {
                if ($binding->type !== ExpressionType::Integer) {
                    continue;
                }

                $low = $lower[$binding->name] ?? null;
                $high = $upper[$binding->name] ?? null;

                if ($low !== null && $high !== null && $low->compareTo($high) > 0) {
                    return ['lower' => $lower, 'upper' => $upper, 'inconsistent' => true];
                }
            }
        }

        return ['lower' => $lower, 'upper' => $upper, 'inconsistent' => false];
    }

    private function floorDiv(BigInteger $numerator, BigInteger $positiveDivisor): BigInteger
    {
        $quotient = $numerator->truncatedQuotient($positiveDivisor);
        $remainder = $numerator->subtract($quotient->multiply($positiveDivisor));

        return $remainder->sign() < 0
            ? $quotient->subtract(BigInteger::fromInt(1))
            : $quotient;
    }

    private function ceilDiv(BigInteger $numerator, BigInteger $positiveDivisor): BigInteger
    {
        $quotient = $numerator->truncatedQuotient($positiveDivisor);
        $remainder = $numerator->subtract($quotient->multiply($positiveDivisor));

        return $remainder->sign() > 0
            ? $quotient->add(BigInteger::fromInt(1))
            : $quotient;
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

        if ($expression instanceof BinaryExpression && $expression->operator === BinaryOperator::Multiply) {
            $leftLiteral = $expression->left instanceof IntegerLiteral ? BigInteger::fromInt($expression->left->value) : null;
            $rightLiteral = $expression->right instanceof IntegerLiteral ? BigInteger::fromInt($expression->right->value) : null;

            if ($leftLiteral !== null && $rightLiteral !== null) {
                return [
                    'constant' => $leftLiteral->multiply($rightLiteral),
                    'coefficients' => [],
                ];
            }

            if ($leftLiteral !== null) {
                $form = $this->linearForm($expression->right, $bindings);

                return $form === null ? null : $this->scaleLinear($form, $leftLiteral);
            }

            if ($rightLiteral !== null) {
                $form = $this->linearForm($expression->left, $bindings);

                return $form === null ? null : $this->scaleLinear($form, $rightLiteral);
            }

            return null;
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
     * @param  array{constant: BigInteger, coefficients: array<string, BigInteger>}  $form
     * @return array{constant: BigInteger, coefficients: array<string, BigInteger>}
     */
    private function scaleLinear(array $form, BigInteger $factor): array
    {
        $coefficients = [];

        foreach ($form['coefficients'] as $name => $coefficient) {
            $coefficients[$name] = $coefficient->multiply($factor);
        }

        return [
            'constant' => $form['constant']->multiply($factor),
            'coefficients' => $coefficients,
        ];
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
    private function candidatesFor(
        VariableBinding $binding,
        array $literals,
        ?BigInteger $lower = null,
        ?BigInteger $upper = null,
    ): array {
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

        $one = BigInteger::fromInt(1);
        $values = [];
        $seen = [];

        // Keep the deterministic low-rank baseline attempts at indices 0..4.
        foreach (['0', '1', '-1', '2', '-2'] as $base) {
            $candidate = BigInteger::fromDecimal($base);
            $values[] = $candidate;
            $seen[$candidate->toDecimal()] = true;
        }

        // Place the propagated lower bound at candidate index 5 for every
        // variable, so synchronized ranks reach the tight lower-bound tuple
        // immediately even when the bound repeats an earlier baseline value.
        if ($lower !== null) {
            $values[] = $lower;
            $seen[$lower->toDecimal()] = true;
        }

        $ordered = [];

        if ($lower !== null) {
            $ordered[] = $lower;
            $ordered[] = $lower->add($one);
            $ordered[] = $lower->subtract($one);
        }

        if ($upper !== null) {
            $ordered[] = $upper;
            $ordered[] = $upper->subtract($one);
            $ordered[] = $upper->add($one);
        }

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
                $literal->add($one),
                $literal->subtract($one),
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

        foreach ($ordered as $candidate) {
            $key = $candidate->toDecimal();

            if (isset($seen[$key])) {
                continue;
            }

            if ($lower !== null && $candidate->compareTo($lower) < 0) {
                continue;
            }

            if ($upper !== null && $candidate->compareTo($upper) > 0) {
                continue;
            }

            $seen[$key] = true;
            $values[] = $candidate;
        }

        return $values;
    }

    /**
     * @param  array<array-key, mixed>  $assignments
     */
    private function hasOnlyStringKeys(array $assignments): bool
    {
        foreach (array_keys($assignments) as $name) {
            if (! is_string($name)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $assignments
     */
    private function describeAssignment(array $assignments): string
    {
        $parts = [];

        foreach ($assignments as $name => $value) {
            if (! is_string($name)) {
                $parts[] = $this->describeAssignmentValue($value);

                continue;
            }

            $parts[] = sprintf(
                "'%s' => %s",
                addcslashes($name, "'\\"),
                $this->describeAssignmentValue($value),
            );
        }

        return '[' . implode(', ', $parts) . ']';
    }

    private function describeAssignmentValue(mixed $value): string
    {
        if ($value instanceof BigInteger) {
            return $value->toDecimal();
        }

        if ($value instanceof EnumValue) {
            return $value->describe();
        }

        if ($value instanceof \UnitEnum) {
            return $value::class . '::' . $value->name;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_string($value)) {
            return "'" . addcslashes($value, "'\\") . "'";
        }

        if ($value === null) {
            return 'null';
        }

        if (is_float($value)) {
            return var_export($value, true);
        }

        return get_debug_type($value);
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
