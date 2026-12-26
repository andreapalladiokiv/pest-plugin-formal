<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

use Pest\Formal\Source\PhpTargetPlatform;
use RuntimeException;

/**
 * Differential suite comparing formal PHP integer outcomes with a real PHP
 * process over deterministic boundary pairs. A clean run is sampled runtime
 * agreement, never a mathematical proof.
  * @api
  */
final class ArithmeticDifferentialSuite
{
    /**
     * Operations outside the formal PHP integer fragment.
     *
     * @var list<string>
     */
    public const array EXCLUDED_ARITHMETIC = [
        'floating-point operators and `/` (PHP float results, rounding and NaN/INF)',
        'modulo `%` including its PHP_INT_MIN % -1 special case',
        'exponentiation `**`, bitwise operators, shifts, increment/decrement and compound assignments',
        'casts, numeric-string coercion and non-strict typing',
        'arbitrary-precision extensions (bcmath/gmp) and userland overflow checks',
        'exact decimal value of float overflow promotions (the runtime type float is compared; the rounded value is retained in the observation)',
    ];

    public function __construct(
        private readonly ArithmeticModel $model = new PhpArithmeticModel(),
        private readonly ?PhpArithmeticProbe $probe = null,
        private readonly PhpTargetPlatform $platform = new PhpTargetPlatform(),
    ) {}

    /**
     * @param  list<int>|null  $values
     */
    public function run(?array $values = null): ArithmeticDifferentialReport
    {
        $probe = $this->probe ?? new PhpArithmeticProbe();
        $cases = ArithmeticEdgeCases::generate($values);
        $observations = $probe->observeBatch($cases);
        $matched = 0;
        $discrepancies = [];

        foreach ($cases as $index => $case) {
            if (! array_key_exists($index, $observations)) {
                throw new RuntimeException("Arithmetic probe omitted observation at index {$index} for case {$case->describe()}.");
            }

            $observed = $observations[$index];

            if ($observed->operation !== $case->operation
                || $observed->left !== $case->left
                || $observed->right !== $case->right) {
                throw new RuntimeException(sprintf(
                    'Arithmetic probe observation at index %d does not match requested case %s; got %s(%d, %d).',
                    $index,
                    $case->describe(),
                    $observed->operation->value,
                    $observed->left,
                    $observed->right,
                ));
            }

            $expected = $this->model->evaluate($case->operation, $case->left, $case->right);
            $reason = $observed->mismatch($expected, $this->platform);

            if ($reason === null) {
                $matched++;
            } else {
                $discrepancies[] = new ArithmeticDiscrepancy($case, $expected, $observed, $reason);
            }
        }

        return new ArithmeticDifferentialReport(
            platform: $this->platform,
            totalCases: count($cases),
            matchedCases: $matched,
            discrepancies: $discrepancies,
            excludedArithmetic: self::EXCLUDED_ARITHMETIC,
            probeScript: $probe->scriptPath,
        );
    }

    public function replay(ArithmeticDiscrepancy $discrepancy): PhpArithmeticObservation
    {
        return ($this->probe ?? new PhpArithmeticProbe())->observe($discrepancy->case);
    }
}
