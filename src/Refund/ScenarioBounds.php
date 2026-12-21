<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;

/**
 * @api
 */
final readonly class ScenarioBounds
{
    public function __construct(
        public int $maxSeed,
        public int $maxSteps,
        public int $seededCapturedMin,
        public int $seededCapturedMax,
        public int $seededIdMin,
        public int $seededIdMax,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'bounds'): self
    {
        foreach (['maxSeed', 'maxSteps', 'seededCapturedMin', 'seededCapturedMax', 'seededIdMin', 'seededIdMax'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidArgumentException("Missing {$field}.{$key}.");
            }
        }

        return new self(
            IntegerCodec::decode($data['maxSeed'], "{$field}.maxSeed"),
            self::smallInt($data['maxSteps'], "{$field}.maxSteps"),
            self::smallInt($data['seededCapturedMin'], "{$field}.seededCapturedMin"),
            self::smallInt($data['seededCapturedMax'], "{$field}.seededCapturedMax"),
            self::smallInt($data['seededIdMin'], "{$field}.seededIdMin"),
            self::smallInt($data['seededIdMax'], "{$field}.seededIdMax"),
        );
    }

    /**
     * @return array{maxSeed: string, maxSteps: int, seededCapturedMin: int, seededCapturedMax: int, seededIdMin: int, seededIdMax: int}
     */
    public function toArray(): array
    {
        return [
            'maxSeed' => IntegerCodec::encode($this->maxSeed),
            'maxSteps' => $this->maxSteps,
            'seededCapturedMin' => $this->seededCapturedMin,
            'seededCapturedMax' => $this->seededCapturedMax,
            'seededIdMin' => $this->seededIdMin,
            'seededIdMax' => $this->seededIdMax,
        ];
    }

    private static function smallInt(mixed $value, string $field): int
    {
        if (! is_int($value)) {
            throw new InvalidArgumentException("Field {$field} must be a JSON integer.");
        }

        return $value;
    }
}
