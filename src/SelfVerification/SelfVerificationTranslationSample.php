<?php

declare(strict_types=1);

namespace Pest\Formal\SelfVerification;

use InvalidArgumentException;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\BinaryOperator;
use Pest\Formal\Expression\BooleanLiteral;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\IntegerLiteral;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Expression\VariableReference;

/**
 * One reviewed expression sample exported from the Lean self-verification
 * model. The PHP conformance runner rebuilds the actual typed expression and
 * compares the actual translator and PHP reference semantics with the model.
  * @api
 */
final readonly class SelfVerificationTranslationSample
{
    /**
     * @param  list<SelfVerificationBinding>  $bindings
     * @param  array<string, mixed>  $assumption  Model AST JSON.
     * @param  array<string, mixed>  $conclusion  Model AST JSON.
     * @param  list<SelfVerificationAssignment>  $assignments
     */
    public function __construct(
        public string $name,
        public array $bindings,
        public array $assumption,
        public array $conclusion,
        public string $expectedProposition,
        public array $assignments,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Self-verification translation sample name must not be empty.');
        }

        if ($expectedProposition === '') {
            throw new InvalidArgumentException('Self-verification translation sample has an empty expected proposition.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['name', 'bindings', 'assumption', 'conclusion', 'expectedProposition', 'assignments'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidArgumentException("Missing self-verification translation sample field: {$key}.");
            }
        }

        if (! is_string($data['name']) || ! is_array($data['bindings'])
            || ! is_array($data['assumption']) || ! is_array($data['conclusion'])
            || ! is_string($data['expectedProposition']) || ! is_array($data['assignments'])) {
            throw new InvalidArgumentException('Malformed self-verification translation sample.');
        }

        $bindings = [];

        foreach ($data['bindings'] as $index => $binding) {
            if (! is_array($binding) || ! isset($binding['name'], $binding['type'])
                || ! is_string($binding['name']) || ! is_string($binding['type'])) {
                throw new InvalidArgumentException("Malformed self-verification binding at index {$index}.");
            }

            $bindings[] = new SelfVerificationBinding($binding['name'], $binding['type']);
        }

        if ($bindings === []) {
            throw new InvalidArgumentException('Self-verification translation sample must declare at least one binding.');
        }

        $assignments = [];

        foreach ($data['assignments'] as $index => $assignment) {
            if (! is_array($assignment)) {
                throw new InvalidArgumentException("Malformed self-verification assignment at index {$index}.");
            }

            $assignments[] = SelfVerificationAssignment::fromArray($assignment);
        }

        return new self(
            $data['name'],
            $bindings,
            $data['assumption'],
            $data['conclusion'],
            $data['expectedProposition'],
            $assignments,
        );
    }

    public function property(): PropertySpecification
    {
        $bindings = [];

        foreach ($this->bindings as $binding) {
            $bindings[] = new VariableBinding($binding->name, $binding->expressionType());
        }

        $assumption = $this->buildBoolean($this->assumption, $bindings);
        $conclusion = $this->buildBoolean($this->conclusion, $bindings);

        return new PropertySpecification('self-verification ' . $this->name, $bindings, $assumption, $conclusion);
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  list<VariableBinding>  $bindings
     */
    private function buildInteger(array $node, array $bindings): Expression
    {
        $kind = $node['kind'] ?? null;

        if ($kind === 'int_lit') {
            $value = $node['value'] ?? null;

            if (! is_string($value) || preg_match('/^-?(0|[1-9][0-9]*)$/', $value) !== 1) {
                throw new InvalidArgumentException('Invalid exported integer literal.');
            }

            $int = filter_var($value, FILTER_VALIDATE_INT);

            if ($int === false) {
                throw new InvalidArgumentException("Exported integer literal is outside the PHP range: {$value}");
            }

            return new IntegerLiteral($int);
        }

        if ($kind === 'int_var') {
            return new VariableReference($this->variableName($node, $bindings, ExpressionType::Integer), ExpressionType::Integer);
        }

        if ($kind === 'int_add' || $kind === 'int_sub') {
            if (! isset($node['left'], $node['right']) || ! is_array($node['left']) || ! is_array($node['right'])) {
                throw new InvalidArgumentException('Malformed exported integer operation.');
            }

            return new BinaryExpression(
                $kind === 'int_add' ? BinaryOperator::Add : BinaryOperator::Subtract,
                $this->buildInteger($node['left'], $bindings),
                $this->buildInteger($node['right'], $bindings),
            );
        }

        throw new InvalidArgumentException('Unsupported exported integer AST node.');
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  list<VariableBinding>  $bindings
     */
    private function buildBoolean(array $node, array $bindings): Expression
    {
        $kind = $node['kind'] ?? null;

        if ($kind === 'bool_lit') {
            if (! array_key_exists('value', $node) || ! is_bool($node['value'])) {
                throw new InvalidArgumentException('Malformed exported Boolean literal.');
            }

            return new BooleanLiteral($node['value']);
        }

        if ($kind === 'bool_var') {
            return new VariableReference($this->variableName($node, $bindings, ExpressionType::Boolean), ExpressionType::Boolean);
        }

        if ($kind === 'compare') {
            if (! isset($node['op'], $node['left'], $node['right'])
                || ! is_string($node['op']) || ! is_array($node['left']) || ! is_array($node['right'])) {
                throw new InvalidArgumentException('Malformed exported comparison.');
            }

            $operator = match ($node['op']) {
                'lt' => BinaryOperator::LessThan,
                'le' => BinaryOperator::LessOrEqual,
                'gt' => BinaryOperator::GreaterThan,
                'ge' => BinaryOperator::GreaterOrEqual,
                'eq' => BinaryOperator::Equal,
                'ne' => BinaryOperator::NotEqual,
                default => throw new InvalidArgumentException("Unsupported exported comparison operator: {$node['op']}"),
            };

            return new BinaryExpression(
                $operator,
                $this->buildInteger($node['left'], $bindings),
                $this->buildInteger($node['right'], $bindings),
            );
        }

        if ($kind === 'and') {
            if (! isset($node['left'], $node['right']) || ! is_array($node['left']) || ! is_array($node['right'])) {
                throw new InvalidArgumentException('Malformed exported conjunction.');
            }

            return new BinaryExpression(
                BinaryOperator::And,
                $this->buildBoolean($node['left'], $bindings),
                $this->buildBoolean($node['right'], $bindings),
            );
        }

        throw new InvalidArgumentException('Unsupported exported Boolean AST node.');
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  list<VariableBinding>  $bindings
     */
    private function variableName(array $node, array $bindings, ExpressionType $type): string
    {
        $name = $node['name'] ?? null;

        if (! is_string($name)) {
            throw new InvalidArgumentException('Malformed exported variable reference.');
        }

        foreach ($bindings as $binding) {
            if ($binding->name === $name && $binding->type === $type) {
                return $name;
            }
        }

        throw new InvalidArgumentException("Exported variable {$name} is not declared with type {$type->value}.");
    }
}
