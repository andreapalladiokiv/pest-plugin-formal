<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

use InvalidArgumentException;

/**
 * @api
 */
final readonly class ArithmeticBoundaryCase
{
    public function __construct(
        public ArithmeticOperation $operation,
        public int $left,
        public int $right,
    ) {}

    public function id(): string
    {
        return "{$this->operation->value}:{$this->left}:{$this->right}";
    }

    /**
     * @return array{operation: string, left: string, right: string}
     */
    public function toArray(): array
    {
        return [
            'operation' => $this->operation->value,
            'left' => (string) $this->left,
            'right' => (string) $this->right,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $operation = $data['operation'] ?? null;
        $left = $data['left'] ?? null;
        $right = $data['right'] ?? null;

        if (! is_string($operation) || ! is_string($left) || ! is_string($right)) {
            throw new InvalidArgumentException('Arithmetic case requires string operation, left and right fields.');
        }

        $parsedOperation = ArithmeticOperation::tryFrom($operation);

        if ($parsedOperation === null) {
            throw new InvalidArgumentException("Unsupported arithmetic operation: {$operation}");
        }

        return new self(
            $parsedOperation,
            self::parseOperand($left, 'left'),
            self::parseOperand($right, 'right'),
        );
    }

    public function describe(): string
    {
        return sprintf('%s(%d, %d)', $this->operation->value, $this->left, $this->right);
    }

    private static function parseOperand(string $value, string $field): int
    {
        if (preg_match('/^-?(?:0|[1-9][0-9]*)$/', $value) !== 1) {
            throw new InvalidArgumentException("Field {$field} must be a decimal integer string.");
        }

        $decoded = (int) $value;

        if ((string) $decoded !== $value) {
            throw new InvalidArgumentException("Field {$field} is outside the native signed integer range: {$value}");
        }

        return $decoded;
    }
}
