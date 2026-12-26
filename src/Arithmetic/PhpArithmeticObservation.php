<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

use InvalidArgumentException;
use Pest\Formal\Source\PhpTargetPlatform;

/**
 * Observation produced by executing a native PHP arithmetic expression in a
 * real subprocess, including runtime type or exception class.
  * @api
  */
final readonly class PhpArithmeticObservation
{
    private function __construct(
        public ArithmeticOperation $operation,
        public int $left,
        public int $right,
        public string $phpVersion,
        public int $phpIntSize,
        public string $phpIntMin,
        public string $phpIntMax,
        public string $status,
        public ?string $type = null,
        public ?string $value = null,
        public ?string $exceptionClass = null,
        public ?string $exceptionMessage = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $operation = $data['operation'] ?? null;
        $parsedOperation = is_string($operation) ? ArithmeticOperation::tryFrom($operation) : null;

        if ($parsedOperation === null) {
            throw new InvalidArgumentException('Observation has an invalid operation.');
        }

        $left = self::requiredString($data, 'left');
        $right = self::requiredString($data, 'right');
        $status = self::requiredString($data, 'status');

        if (! is_int($data['phpIntSize'] ?? null)) {
            throw new InvalidArgumentException('Observation requires integer phpIntSize.');
        }

        $case = new ArithmeticBoundaryCase($parsedOperation, (int) $left, (int) $right);
        if ((string) $case->left !== $left || (string) $case->right !== $right) {
            throw new InvalidArgumentException('Observation operands are outside the native signed integer range.');
        }

        if ($status === 'value') {
            return new self(
                operation: $parsedOperation,
                left: $case->left,
                right: $case->right,
                phpVersion: self::requiredString($data, 'phpVersion'),
                phpIntSize: $data['phpIntSize'],
                phpIntMin: self::requiredString($data, 'phpIntMin'),
                phpIntMax: self::requiredString($data, 'phpIntMax'),
                status: 'value',
                type: self::requiredString($data, 'type'),
                value: self::requiredString($data, 'value'),
            );
        }

        if ($status === 'exception') {
            return new self(
                operation: $parsedOperation,
                left: $case->left,
                right: $case->right,
                phpVersion: self::requiredString($data, 'phpVersion'),
                phpIntSize: $data['phpIntSize'],
                phpIntMin: self::requiredString($data, 'phpIntMin'),
                phpIntMax: self::requiredString($data, 'phpIntMax'),
                status: 'exception',
                exceptionClass: self::requiredString($data, 'class'),
                exceptionMessage: isset($data['message']) && is_string($data['message']) ? $data['message'] : null,
            );
        }

        throw new InvalidArgumentException("Observation has an invalid status: {$status}");
    }

    public function isValue(): bool
    {
        return $this->status === 'value';
    }

    public function isException(): bool
    {
        return $this->status === 'exception';
    }

    /**
     * Returns null when the formal outcome matches values, runtime types and
     * exception classes; otherwise returns a precise mismatch reason.
     */
    public function mismatch(PhpArithmeticOutcome $expected, ?PhpTargetPlatform $target = null): ?string
    {
        $target ??= new PhpTargetPlatform();

        if (! str_starts_with($this->phpVersion, $target->phpSeries . '.')
            || $this->phpIntSize !== intdiv($target->intBits, 8)
            || $this->phpIntMin !== (string) $target->intMin
            || $this->phpIntMax !== (string) $target->intMax) {
            return sprintf(
                'observer target mismatch: observed PHP %s, %d-bit [%s..%s], expected %s',
                $this->phpVersion,
                $this->phpIntSize,
                $this->phpIntMin,
                $this->phpIntMax,
                $target->describe(),
            );
        }

        if ($expected->isValue()) {
            if (! $this->isValue()) {
                return sprintf('expected value(%d), observed %s%s', $expected->value, $this->status, $this->exceptionClass !== null ? ' ' . $this->exceptionClass : '');
            }

            if ($this->type !== 'int') {
                return sprintf('expected runtime type int, observed %s', $this->type ?? 'unknown');
            }

            if ($this->value !== (string) $expected->value) {
                return sprintf('expected value %d, observed %s', $expected->value, $this->value ?? 'unknown');
            }

            return null;
        }

        if ($expected->isOverflow()) {
            if (! $this->isValue()) {
                return sprintf('expected overflow promotion to float, observed %s%s', $this->status, $this->exceptionClass !== null ? ' ' . $this->exceptionClass : '');
            }

            if ($this->type !== 'float') {
                return sprintf('expected overflow runtime type float, observed %s', $this->type ?? 'unknown');
            }

            return null;
        }

        $expectedClass = $expected->exceptionClass();
        if (! $this->isException()) {
            return sprintf('expected exception %s, observed status %s', $expectedClass, $this->status);
        }

        if ($this->exceptionClass !== $expectedClass) {
            return sprintf('expected exception %s, observed %s', $expectedClass, $this->exceptionClass);
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'operation' => $this->operation->value,
            'left' => (string) $this->left,
            'right' => (string) $this->right,
            'phpVersion' => $this->phpVersion,
            'phpIntSize' => $this->phpIntSize,
            'phpIntMin' => $this->phpIntMin,
            'phpIntMax' => $this->phpIntMax,
            'status' => $this->status,
            'type' => $this->type,
            'value' => $this->value,
            'class' => $this->exceptionClass,
            'message' => $this->exceptionMessage,
        ];
    }

    public function describe(): string
    {
        if ($this->isValue()) {
            return sprintf('value type=%s value=%s (PHP %s)', $this->type, $this->value, $this->phpVersion);
        }

        return sprintf('exception class=%s message=%s (PHP %s)', $this->exceptionClass, $this->exceptionMessage, $this->phpVersion);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function requiredString(array $data, string $field): string
    {
        if (! isset($data[$field]) || ! is_string($data[$field])) {
            throw new InvalidArgumentException("Observation requires string field: {$field}");
        }

        return $data[$field];
    }
}
