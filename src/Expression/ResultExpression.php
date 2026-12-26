<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

use InvalidArgumentException;
use Pest\Formal\Domain\FiniteEnum;

/**
 * Reference to the value returned by the contract method, written by calling
 * the method itself with its own parameters in order. It denotes the result
 * symbolically: the method is never called again to evaluate it.
 *
 * @api
 */
final readonly class ResultExpression implements Expression
{
    public const string ASSIGNMENT_KEY = "\0contract_result";

    /** @var list<string> */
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
            throw new InvalidArgumentException('Result method name must not be empty.');
        }

        if (! array_is_list($arguments)) {
            throw new InvalidArgumentException('Result call arguments must be a list of parameter names.');
        }

        $validated = [];

        foreach ($arguments as $argument) {
            if (! is_string($argument) || trim($argument) === '') {
                throw new InvalidArgumentException('Result call arguments must be non-empty parameter names.');
            }

            $validated[] = $argument;
        }

        if ($type === ExpressionType::Enum && ($enumClass === null || trim($enumClass) === '')) {
            throw new InvalidArgumentException("Result expression {$methodName}() requires an enum class.");
        }

        if ($type !== ExpressionType::Enum && $enumClass !== null) {
            throw new InvalidArgumentException("Result expression {$methodName}() may only carry an enum class for enum type.");
        }

        if ($type === ExpressionType::ValueObject && ($valueObjectClass === null || trim($valueObjectClass) === '')) {
            throw new InvalidArgumentException("Result expression {$methodName}() requires a value-object class.");
        }

        if ($type !== ExpressionType::ValueObject && $valueObjectClass !== null) {
            throw new InvalidArgumentException("Result expression {$methodName}() may only carry a value-object class for value-object type.");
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
            static fn(string $name): string => '$' . $name,
            $this->arguments,
        )) . ')';
    }
}
