<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

use InvalidArgumentException;

/**
 * Explicit result of a modelled PHP integer operation: an in-range value or a
 * distinguished overflow/exception outcome. Overflow is never collapsed into
 * mathematical integer arithmetic or silently coerced to an int.
  * @api
  */
final readonly class PhpArithmeticOutcome
{
    private function __construct(
        public ArithmeticOutcomeKind $kind,
        public ?int $value = null,
    ) {
        if ($kind === ArithmeticOutcomeKind::Value && $value === null) {
            throw new InvalidArgumentException('A value outcome requires an integer value.');
        }

        if ($kind !== ArithmeticOutcomeKind::Value && $value !== null) {
            throw new InvalidArgumentException('Only a value outcome may carry an integer value.');
        }
    }

    public static function value(int $value): self
    {
        return new self(ArithmeticOutcomeKind::Value, $value);
    }

    public static function overflow(): self
    {
        return new self(ArithmeticOutcomeKind::Overflow);
    }

    public static function divisionByZero(): self
    {
        return new self(ArithmeticOutcomeKind::DivisionByZero);
    }

    public static function arithmeticError(): self
    {
        return new self(ArithmeticOutcomeKind::ArithmeticError);
    }

    public function isValue(): bool
    {
        return $this->kind === ArithmeticOutcomeKind::Value;
    }

    public function isOverflow(): bool
    {
        return $this->kind === ArithmeticOutcomeKind::Overflow;
    }

    public function isException(): bool
    {
        return $this->kind === ArithmeticOutcomeKind::DivisionByZero
            || $this->kind === ArithmeticOutcomeKind::ArithmeticError;
    }

    /**
     * Runtime type observed from native PHP for this outcome, when it produces
     * a value. Integer overflow is promoted to float by PHP.
     */
    public function expectedRuntimeType(): ?string
    {
        return match ($this->kind) {
            ArithmeticOutcomeKind::Value => 'int',
            ArithmeticOutcomeKind::Overflow => 'float',
            default => null,
        };
    }

    public function exceptionClass(): ?string
    {
        return match ($this->kind) {
            ArithmeticOutcomeKind::DivisionByZero => 'DivisionByZeroError',
            ArithmeticOutcomeKind::ArithmeticError => 'ArithmeticError',
            default => null,
        };
    }

    public function describe(): string
    {
        return match ($this->kind) {
            ArithmeticOutcomeKind::Value => 'value(' . ((string) $this->value) . ')',
            ArithmeticOutcomeKind::Overflow => 'overflow (PHP promotes to float)',
            ArithmeticOutcomeKind::DivisionByZero => 'division_by_zero (DivisionByZeroError)',
            ArithmeticOutcomeKind::ArithmeticError => 'arithmetic_error (ArithmeticError)',
        };
    }

    /**
     * @return array{kind: string, value: ?string}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'value' => $this->value === null ? null : (string) $this->value,
        ];
    }
}
