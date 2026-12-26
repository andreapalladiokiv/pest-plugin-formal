<?php

declare(strict_types=1);

namespace Pest\Formal\Source;

/**
 * The explicitly declared PHP runtime target for source-level reasoning.
 *
 * Formal expressions use unbounded mathematical integers. Any attempt to
 * relate them to PHP source must name the target platform whose native
 * integers, overflow promotion, strict typing and exceptional paths were
 * observed. A different runtime (for example a 32-bit build or PHP 8.3) is
 * rejected instead of silently inheriting assumptions that do not hold.
  * @api
  */
final readonly class PhpTargetPlatform
{
    public const string TARGET = 'php-8.4-64bit';

    public const string PHP_SERIES = '8.4';

    public const int INT_BITS = 64;

    public function __construct(
        public string $phpSeries = self::PHP_SERIES,
        public int $intBits = self::INT_BITS,
        public int $intMin = self::INT_MIN_VALUE,
        public int $intMax = self::INT_MAX_VALUE,
        public bool $strictTypes = true,
        private ?PhpRuntimeSnapshot $runtime = null,
    ) {
        if ($phpSeries !== self::PHP_SERIES) {
            throw new \InvalidArgumentException("Unsupported PHP target series: {$phpSeries}");
        }

        if ($intBits !== self::INT_BITS || $intMin !== self::INT_MIN_VALUE || $intMax !== self::INT_MAX_VALUE) {
            throw new \InvalidArgumentException('Only the signed 64-bit PHP integer range is declared for this target.');
        }

        if (! $strictTypes) {
            throw new \InvalidArgumentException('The declared target requires declare(strict_types=1).');
        }
    }

    public const int INT_MIN_VALUE = -9223372036854775807 - 1;

    public const int INT_MAX_VALUE = 9223372036854775807;

    public static function declared(): self
    {
        return new self();
    }

    /**
     * Whether the currently executing PHP process matches the declared target.
     */
    public function matchesRuntime(): bool
    {
        $runtime = $this->runtime ?? PhpRuntimeSnapshot::current();

        return str_starts_with($runtime->phpVersion, $this->phpSeries . '.')
            && $runtime->intSize === intdiv($this->intBits, 8)
            && $runtime->intMin === $this->intMin
            && $runtime->intMax === $this->intMax;
    }

    public function assertRuntimeMatches(): void
    {
        if ($this->matchesRuntime()) {
            return;
        }

        $runtime = $this->runtime ?? PhpRuntimeSnapshot::current();

        throw new \RuntimeException(
            'Current PHP runtime does not match the declared target: target ' . $this->describe() . ', runtime ' . $runtime->describe() . '.',
        );
    }

    public function describe(): string
    {
        return sprintf(
            '%s (PHP %s, %d-bit signed integers %d..%d, strict_types=1)',
            self::TARGET,
            $this->phpSeries,
            $this->intBits,
            $this->intMin,
            $this->intMax,
        );
    }
}
