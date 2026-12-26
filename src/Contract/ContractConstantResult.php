<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;

/**
 * Result of resolving a class constant or enum case for a contract condition.
 *
 * @internal
 */
final readonly class ContractConstantResult
{
    private function __construct(
        public ?ExpressionType $type,
        public int|bool|null $scalarValue = null,
        public ?string $enumClass = null,
        public ?string $caseName = null,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
    ) {}

    public static function integer(int $value): self
    {
        return new self(ExpressionType::Integer, scalarValue: $value);
    }

    public static function boolean(bool $value): self
    {
        return new self(ExpressionType::Boolean, scalarValue: $value);
    }

    public static function enumCase(string $enumClass, string $caseName): self
    {
        return new self(ExpressionType::Enum, enumClass: $enumClass, caseName: $caseName);
    }

    public static function error(string $code, string $message): self
    {
        return new self(null, errorCode: $code, errorMessage: $message);
    }

    public function isError(): bool
    {
        return $this->errorCode !== null;
    }

    public function expression(\Pest\Formal\Expression\SourceSpan $span): Expression
    {
        if ($this->type === ExpressionType::Integer && is_int($this->scalarValue)) {
            return new \Pest\Formal\Expression\IntegerLiteral($this->scalarValue, $span);
        }

        if ($this->type === ExpressionType::Boolean && is_bool($this->scalarValue)) {
            return new \Pest\Formal\Expression\BooleanLiteral($this->scalarValue, $span);
        }

        if ($this->type === ExpressionType::Enum && $this->enumClass !== null && $this->caseName !== null) {
            return new \Pest\Formal\Expression\EnumCaseReference($this->enumClass, $this->caseName, $span);
        }

        throw new \LogicException('Cannot build an expression from a failed or malformed constant resolution.');
    }
}
