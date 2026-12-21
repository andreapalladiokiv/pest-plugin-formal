<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

/**
 * @api
 */
final readonly class ArithmeticDiscrepancy
{
    public function __construct(
        public ArithmeticBoundaryCase $case,
        public PhpArithmeticOutcome $expected,
        public PhpArithmeticObservation $observed,
        public string $reason,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'case' => $this->case->toArray(),
            'expected' => $this->expected->toArray(),
            'observed' => $this->observed->toArray(),
            'reason' => $this->reason,
        ];
    }

    public function describe(): string
    {
        return sprintf(
            'operation=%s left=%d right=%d expected=%s observed=%s mismatch=%s',
            $this->case->operation->value,
            $this->case->left,
            $this->case->right,
            $this->expected->describe(),
            $this->observed->describe(),
            $this->reason,
        );
    }
}
