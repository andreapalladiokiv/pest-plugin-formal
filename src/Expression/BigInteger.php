<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

use InvalidArgumentException;

/**
 * Arbitrary-precision signed decimal integer used by the declared semantics.
 *
 * The formal expression model uses unbounded mathematical integers; PHP's
 * native int is only 64-bit and promotes overflow to float. This value object
 * keeps model replay exact for operands outside the native range.
  * @api
  */
final readonly class BigInteger
{
    private function __construct(
        private string $decimal,
    ) {}

    public static function zero(): self
    {
        return new self('0');
    }

    public static function fromInt(int $value): self
    {
        return new self((string) $value);
    }

    public static function fromDecimal(string $value): self
    {
        if (preg_match('/^-?(?:0|[1-9][0-9]*)$/', $value) !== 1) {
            throw new InvalidArgumentException("Invalid decimal integer: {$value}");
        }

        if ($value === '-0') {
            $value = '0';
        }

        return new self($value);
    }

    public function isZero(): bool
    {
        return $this->decimal === '0';
    }

    public function isNegative(): bool
    {
        return str_starts_with($this->decimal, '-');
    }

    public function sign(): int
    {
        return $this->isZero() ? 0 : ($this->isNegative() ? -1 : 1);
    }

    public function negate(): self
    {
        if ($this->isZero()) {
            return $this;
        }

        return new self($this->isNegative() ? substr($this->decimal, 1) : '-' . $this->decimal);
    }

    public function add(self $other): self
    {
        $leftNegative = $this->isNegative();
        $rightNegative = $other->isNegative();
        $left = $leftNegative ? substr($this->decimal, 1) : $this->decimal;
        $right = $rightNegative ? substr($other->decimal, 1) : $other->decimal;

        if ($leftNegative === $rightNegative) {
            $sum = self::addMagnitude($left, $right);

            return new self($leftNegative && $sum !== '0' ? '-' . $sum : $sum);
        }

        $comparison = self::compareMagnitude($left, $right);

        if ($comparison === 0) {
            return self::zero();
        }

        if ($comparison > 0) {
            $difference = self::subtractMagnitude($left, $right);

            return new self($leftNegative ? '-' . $difference : $difference);
        }

        $difference = self::subtractMagnitude($right, $left);

        return new self($rightNegative ? '-' . $difference : $difference);
    }

    public function subtract(self $other): self
    {
        return $this->add($other->negate());
    }

    public function multiply(self $other): self
    {
        if ($this->isZero() || $other->isZero()) {
            return self::zero();
        }

        $left = array_map('intval', array_reverse(str_split($this->absDecimal())));
        $right = array_map('intval', array_reverse(str_split($other->absDecimal())));
        $product = array_fill(0, count($left) + count($right), 0);

        foreach ($left as $i => $leftDigit) {
            foreach ($right as $j => $rightDigit) {
                $product[$i + $j] += $leftDigit * $rightDigit;
            }
        }

        $carry = 0;
        $digits = [];

        foreach ($product as $value) {
            $value += $carry;
            $digits[] = (string) ($value % 10);
            $carry = intdiv($value, 10);
        }

        while ($carry !== 0) {
            $digits[] = (string) ($carry % 10);
            $carry = intdiv($carry, 10);
        }

        $magnitude = self::trimLeadingZeros(implode('', array_reverse($digits)));

        if ($magnitude === '0') {
            return self::zero();
        }

        return new self($this->isNegative() !== $other->isNegative() ? '-' . $magnitude : $magnitude);
    }

    /**
     * Truncating integer division toward zero, matching PHP intdiv() for
     * operands that fit native signed integers. The divisor must not be zero.
     */
    public function truncatedQuotient(self $divisor): self
    {
        if ($divisor->isZero()) {
            throw new InvalidArgumentException('Division by zero is not defined.');
        }

        $magnitude = self::divideMagnitude($this->absDecimal(), $divisor->absDecimal());

        if ($magnitude === '0') {
            return self::zero();
        }

        return new self($this->isNegative() !== $divisor->isNegative() ? '-' . $magnitude : $magnitude);
    }

    public function absDecimal(): string
    {
        return $this->isNegative() ? substr($this->decimal, 1) : $this->decimal;
    }

    public function compareTo(self $other): int
    {
        $leftSign = $this->sign();
        $rightSign = $other->sign();

        if ($leftSign !== $rightSign) {
            return $leftSign <=> $rightSign;
        }

        if ($leftSign === 0) {
            return 0;
        }

        $left = $leftSign < 0 ? substr($this->decimal, 1) : $this->decimal;
        $right = $rightSign < 0 ? substr($other->decimal, 1) : $other->decimal;
        $comparison = self::compareMagnitude($left, $right);

        return $leftSign < 0 ? -$comparison : $comparison;
    }

    public function equals(self $other): bool
    {
        return $this->decimal === $other->decimal;
    }

    public function toDecimal(): string
    {
        return $this->decimal;
    }

    public function toInt(?string $field = null): int
    {
        $min = self::fromInt(PHP_INT_MIN);
        $max = self::fromInt(PHP_INT_MAX);

        if ($this->compareTo($min) < 0 || $this->compareTo($max) > 0) {
            $label = $field !== null ? "Field {$field}" : 'Integer value';

            throw new InvalidArgumentException("{$label} is outside the supported 64-bit PHP integer range: {$this->decimal}");
        }

        return (int) $this->decimal;
    }

    public function __toString(): string
    {
        return $this->decimal;
    }

    private static function divideMagnitude(string $dividend, string $divisor): string
    {
        $quotient = '';
        $remainder = '0';

        for ($index = 0, $length = strlen($dividend); $index < $length; $index++) {
            $remainder = ltrim($remainder . $dividend[$index], '0');

            if ($remainder === '') {
                $remainder = '0';
            }

            $count = 0;

            while (self::compareMagnitude($remainder, $divisor) >= 0) {
                $remainder = self::subtractMagnitude($remainder, $divisor);
                $count++;
            }

            $quotient .= (string) $count;
        }

        return self::trimLeadingZeros($quotient);
    }

    private static function compareMagnitude(string $left, string $right): int
    {
        $leftLength = strlen($left);
        $rightLength = strlen($right);

        if ($leftLength !== $rightLength) {
            return $leftLength <=> $rightLength;
        }

        return $left <=> $right;
    }

    private static function addMagnitude(string $left, string $right): string
    {
        $i = strlen($left) - 1;
        $j = strlen($right) - 1;
        $carry = 0;
        $digits = [];

        while ($i >= 0 || $j >= 0 || $carry !== 0) {
            $sum = $carry;
            $sum += $i >= 0 ? (int) $left[$i--] : 0;
            $sum += $j >= 0 ? (int) $right[$j--] : 0;
            $digits[] = (string) ($sum % 10);
            $carry = intdiv($sum, 10);
        }

        return self::trimLeadingZeros(implode('', array_reverse($digits)));
    }

    /**
     * Requires |left| >= |right|.
     */
    private static function subtractMagnitude(string $left, string $right): string
    {
        $i = strlen($left) - 1;
        $j = strlen($right) - 1;
        $borrow = 0;
        $digits = [];

        while ($i >= 0) {
            $difference = (int) $left[$i--] - $borrow;
            $difference -= $j >= 0 ? (int) $right[$j--] : 0;

            if ($difference < 0) {
                $difference += 10;
                $borrow = 1;
            } else {
                $borrow = 0;
            }

            $digits[] = (string) $difference;
        }

        return self::trimLeadingZeros(implode('', array_reverse($digits)));
    }

    private static function trimLeadingZeros(string $digits): string
    {
        $trimmed = ltrim($digits, '0');

        return $trimmed === '' ? '0' : $trimmed;
    }
}
