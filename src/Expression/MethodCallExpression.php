<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

use InvalidArgumentException;
use Pest\Formal\Domain\FiniteEnum;

/**
 * Call of the contract method with arguments other than its own parameters in
 * order. Unlike ResultExpression, this call invokes the method again at
 * runtime in sampled checks; it has no translation to Lean.
 *
 * @api
 */
final readonly class MethodCallExpression implements Expression
{
    /** @var list<Expression> */
    public array $arguments;

    public ?string $enumClass;

    public ?string $valueObjectClass;

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    public function __construct(
        public string $methodName,
        array $arguments,
        public ExpressionType $type,
        ?string $enumClass = null,
        public ?SourceSpan $span = null,
        ?string $valueObjectClass = null,
        public bool $static = false,
    ) {
        if (trim($methodName) === '') {
            throw new InvalidArgumentException('Method call name must not be empty.');
        }

        if (! array_is_list($arguments)) {
            throw new InvalidArgumentException('Method call arguments must be a list of expressions.');
        }

        $validated = [];

        foreach ($arguments as $argument) {
            if (! $argument instanceof Expression) {
                throw new InvalidArgumentException('Method call arguments must be expressions.');
            }

            $validated[] = $argument;
        }

        if ($type === ExpressionType::Enum && ($enumClass === null || trim($enumClass) === '')) {
            throw new InvalidArgumentException("Method call {$methodName}() requires an enum class for an enum result.");
        }

        if ($type !== ExpressionType::Enum && $enumClass !== null) {
            throw new InvalidArgumentException("Method call {$methodName}() may only carry an enum class for an enum result.");
        }

        if ($type === ExpressionType::ValueObject && ($valueObjectClass === null || trim($valueObjectClass) === '')) {
            throw new InvalidArgumentException("Method call {$methodName}() requires a value-object class for a value-object result.");
        }

        if ($type !== ExpressionType::ValueObject && $valueObjectClass !== null) {
            throw new InvalidArgumentException("Method call {$methodName}() may only carry a value-object class for a value-object result.");
        }

        if ($type === ExpressionType::Enum && enum_exists($enumClass)) {
            $enumClass = FiniteEnum::fromClass($enumClass)->class;
        }

        $this->arguments = $validated;
        $this->enumClass = $enumClass;
        $this->valueObjectClass = $valueObjectClass !== null ? ltrim(trim($valueObjectClass), '\\') : null;
    }

    public function type(): ExpressionType
    {
        return $this->type;
    }

    public function span(): ?SourceSpan
    {
        return $this->span;
    }

    public function formatDeclaration(): string
    {
        $receiver = $this->static ? 'self::' : '$this->';

        return $receiver . $this->methodName . '(' . implode(', ', array_map(
            static fn(Expression $argument): string => self::formatArgument($argument),
            $this->arguments,
        )) . ')';
    }

    private static function formatArgument(Expression $argument): string
    {
        $formatted = ExpressionFormatter::format($argument);

        if ($argument instanceof BinaryExpression
            && str_starts_with($formatted, '(')
            && str_ends_with($formatted, ')')) {
            return substr($formatted, 1, -1);
        }

        return $formatted;
    }
}
