<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use InvalidArgumentException;
use Pest\Formal\Domain\EnumValue;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\BinaryOperator;
use Pest\Formal\Expression\BooleanLiteral;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\IntegerLiteral;
use Pest\Formal\Expression\MatchExpression;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Property\SatisfyingAssignmentSearch;
use Pest\Formal\Semantics\DeclaredSemantics;

/**
 * Deterministic seeded generator of concrete contract inputs that satisfy
 * Requires. Fixed candidates cover 0, 1, -1, PHP_INT_MIN, PHP_INT_MAX and the
 * integer literals/bounds named in Requires; a seeded pseudo-random phase
 * varies inputs; SatisfyingAssignmentSearch adds structurally derived values.
 *
 * @api
 */
final class ContractInputGenerator
{
    public const int DEFAULT_SEED = 0;

    public const int DEFAULT_RANDOM_SAMPLES = 48;

    private const int MAX_CARTESIAN_CANDIDATES = 1024;

    public function __construct(
        private readonly SatisfyingAssignmentSearch $search = new SatisfyingAssignmentSearch(),
        private readonly DeclaredSemantics $semantics = new DeclaredSemantics(),
    ) {}

    /**
     * @return list<array<string, int|bool|\UnitEnum>>
     */
    public function generate(
        MethodContract $contract,
        int $seed = self::DEFAULT_SEED,
        int $randomSamples = self::DEFAULT_RANDOM_SAMPLES,
    ): array {
        if ($randomSamples < 0) {
            throw new InvalidArgumentException('Random sample count must not be negative.');
        }

        $bindings = [];

        foreach ($contract->parameters as $parameter) {
            $bindings[] = new VariableBinding(
                $parameter->name,
                $parameter->type,
                $parameter->span,
                $parameter->enumClass,
            );
        }

        $assumption = $this->conjunction(array_map(
            static fn(ContractClause $clause): Expression => $clause->expression,
            $contract->requires,
        ));
        $property = new PropertySpecification(
            name: 'contract inputs for ' . $contract->target(),
            bindings: $bindings,
            assumption: $assumption,
            conclusion: new BooleanLiteral(true),
        );

        $literals = [];
        $this->collectIntegerLiterals($assumption, $literals);
        $pools = [];

        foreach ($bindings as $binding) {
            $pools[$binding->name] = $this->candidatePool($binding, $literals);
        }

        $results = [];
        $seen = [];
        $foundCandidates = [];

        foreach ($this->search->findAll($property, limit: 32) as $found) {
            $candidate = [];

            foreach ($bindings as $binding) {
                $value = $found[$binding->name] ?? null;
                $normalized = $this->normalizeFoundValue($binding, $value);

                if ($normalized === null) {
                    continue 2;
                }

                $candidate[$binding->name] = $normalized;
            }

            $foundCandidates[] = $candidate;
        }

        $baseline = $foundCandidates[0] ?? null;
        $systematic = $this->systematicCandidates($bindings, $pools, $baseline);

        foreach ($systematic as $candidate) {
            $this->acceptIfSatisfies($property, $candidate, $results, $seen);
        }

        for ($index = 0; $index < $randomSamples; $index++) {
            $candidate = [];

            foreach ($bindings as $binding) {
                $candidate[$binding->name] = $this->randomValue($binding, $pools[$binding->name], $seed, $index);
            }

            $this->acceptIfSatisfies($property, $candidate, $results, $seen);
        }

        foreach ($foundCandidates as $candidate) {
            $this->acceptIfSatisfies($property, $candidate, $results, $seen);
        }

        return $results;
    }

    /**
     * @param  list<VariableBinding>  $bindings
     * @param  array<string, list<int|bool|\UnitEnum>>  $pools
     * @param  array<string, int|bool|\UnitEnum>|null  $satisfyingBaseline
     * @return list<array<string, int|bool|\UnitEnum>>
     */
    private function systematicCandidates(array $bindings, array $pools, ?array $satisfyingBaseline = null): array
    {
        if ($bindings === []) {
            return [[]];
        }

        $product = 1;

        foreach ($bindings as $binding) {
            $product *= max(1, count($pools[$binding->name]));

            if ($product > self::MAX_CARTESIAN_CANDIDATES) {
                break;
            }
        }

        if ($product <= self::MAX_CARTESIAN_CANDIDATES) {
            return $this->cartesianProduct($bindings, $pools, 0, []);
        }

        $candidates = [];
        $baseline = [];

        foreach ($bindings as $binding) {
            $baseline[$binding->name] = $satisfyingBaseline[$binding->name] ?? $pools[$binding->name][0];
        }

        $candidates[] = $baseline;

        foreach ($bindings as $binding) {
            foreach ($pools[$binding->name] as $value) {
                $candidate = $baseline;
                $candidate[$binding->name] = $value;
                $candidates[] = $candidate;
            }
        }

        return $candidates;
    }

    /**
     * @param  list<VariableBinding>  $bindings
     * @param  array<string, list<int|bool|\UnitEnum>>  $pools
     * @param  array<string, int|bool|\UnitEnum>  $prefix
     * @return list<array<string, int|bool|\UnitEnum>>
     */
    private function cartesianProduct(array $bindings, array $pools, int $depth, array $prefix): array
    {
        if ($depth >= count($bindings)) {
            return [$prefix];
        }

        $binding = $bindings[$depth];
        $candidates = [];

        foreach ($pools[$binding->name] as $value) {
            $next = $prefix;
            $next[$binding->name] = $value;
            $candidates = [...$candidates, ...$this->cartesianProduct($bindings, $pools, $depth + 1, $next)];
        }

        return $candidates;
    }

    /**
     * @param  list<BigInteger>  $literals
     * @return list<int|bool|\UnitEnum>
     */
    private function candidatePool(VariableBinding $binding, array $literals): array
    {
        if ($binding->type === ExpressionType::Boolean) {
            return [false, true];
        }

        if ($binding->type === ExpressionType::Enum) {
            $values = [];
            $class = (string) $binding->enumClass;

            foreach ($class::cases() as $case) {
                $values[] = $case;
            }

            return $values;
        }

        $raw = [0, 1, -1, PHP_INT_MIN, PHP_INT_MAX, 2, -2];
        $one = BigInteger::fromInt(1);

        foreach ($literals as $literal) {
            foreach ([
                $literal,
                $literal->subtract($one),
                $literal->add($one),
                $literal->negate(),
            ] as $candidate) {
                $int = $this->toIntOrNull($candidate);

                if ($int !== null) {
                    $raw[] = $int;
                }
            }
        }

        $values = [];
        $seen = [];

        foreach ($raw as $value) {
            $key = (string) $value;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $values[] = $value;
        }

        return $values;
    }

    /**
     * @param  list<int|bool|\UnitEnum>  $pool
     */
    private function randomValue(VariableBinding $binding, array $pool, int $seed, int $sample): int|bool|\UnitEnum
    {
        if ($binding->type === ExpressionType::Boolean) {
            return $this->deterministicIndex($seed, "{$sample}:{$binding->name}:bool", 2) === 1;
        }

        if ($binding->type === ExpressionType::Enum) {
            return $pool[$this->deterministicIndex($seed, "{$sample}:{$binding->name}:enum", count($pool))];
        }

        $mode = $this->deterministicIndex($seed, "{$sample}:{$binding->name}:mode", 4);

        if ($mode === 0) {
            return $pool[$this->deterministicIndex($seed, "{$sample}:{$binding->name}:pool", count($pool))];
        }

        if ($mode === 1) {
            $small = $this->deterministicIndex($seed, "{$sample}:{$binding->name}:small", 2001) - 1000;

            return $small;
        }

        if ($mode === 2) {
            return PHP_INT_MIN + $this->deterministicIndex($seed, "{$sample}:{$binding->name}:min", 1001);
        }

        return PHP_INT_MAX - $this->deterministicIndex($seed, "{$sample}:{$binding->name}:max", 1001);
    }

    private function deterministicIndex(int $seed, string $label, int $modulo): int
    {
        if ($modulo <= 1) {
            return 0;
        }

        $hash = hash('sha256', $seed . ':' . $label);
        $value = (int) hexdec(substr($hash, 0, 6));

        return $value % $modulo;
    }

    /**
     * @param  array<string, int|bool|\UnitEnum>  $candidate
     * @param  list<array<string, int|bool|\UnitEnum>>  $results
     * @param  array<string, true>  $seen
     */
    private function acceptIfSatisfies(
        PropertySpecification $property,
        array $candidate,
        array &$results,
        array &$seen,
    ): void {
        $key = $this->assignmentKey($property->bindings, $candidate);

        if (isset($seen[$key])) {
            return;
        }

        $replay = $this->semantics->tryReplay($property, $candidate);

        if ($replay->error !== null || ! $replay->assumptionSatisfied) {
            return;
        }

        $seen[$key] = true;
        $results[] = $candidate;
    }

    /**
     * @param  list<VariableBinding>  $bindings
     * @param  array<string, int|bool|\UnitEnum>  $candidate
     */
    private function assignmentKey(array $bindings, array $candidate): string
    {
        $parts = [];

        foreach ($bindings as $binding) {
            $value = $candidate[$binding->name] ?? null;

            if (is_int($value)) {
                $parts[] = $binding->name . '=i:' . $value;
            } elseif (is_bool($value)) {
                $parts[] = $binding->name . '=b:' . ($value ? '1' : '0');
            } elseif ($value instanceof \UnitEnum) {
                $parts[] = $binding->name . '=e:' . $value::class . '::' . $value->name;
            } else {
                $parts[] = $binding->name . '=?:' . get_debug_type($value);
            }
        }

        return implode('|', $parts);
    }

    private function normalizeFoundValue(VariableBinding $binding, mixed $value): int|bool|\UnitEnum|null
    {
        if ($binding->type === ExpressionType::Integer) {
            if ($value instanceof BigInteger) {
                return $this->toIntOrNull($value);
            }

            return is_int($value) ? $value : null;
        }

        if ($binding->type === ExpressionType::Boolean) {
            return is_bool($value) ? $value : null;
        }

        if ($value instanceof EnumValue) {
            $class = (string) $binding->enumClass;

            foreach ($class::cases() as $case) {
                if ($case->name === $value->caseName) {
                    return $case;
                }
            }
        }

        if ($value instanceof \UnitEnum && $value::class === $binding->enumClass) {
            return $value;
        }

        return null;
    }

    private function toIntOrNull(BigInteger $value): ?int
    {
        try {
            return $value->toInt();
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param  list<Expression>  $expressions
     */
    private function conjunction(array $expressions): Expression
    {
        if ($expressions === []) {
            return new BooleanLiteral(true);
        }

        $result = array_shift($expressions);

        foreach ($expressions as $expression) {
            $result = new BinaryExpression(BinaryOperator::And, $result, $expression);
        }

        return $result;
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
