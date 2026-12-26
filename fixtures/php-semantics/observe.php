<?php

declare(strict_types=1);

require_once __DIR__ . '/src/ArithmeticMethods.php';

use PestFormalFixture\PhpSemantics\AverageCalculation;
use PestFormalFixture\PhpSemantics\DivisionMethod;
use PestFormalFixture\PhpSemantics\SubtractionMethod;

/**
 * @param  array<int, mixed>  $arguments
 * @return array<string, mixed>
 */
function observe(callable $operation, array $arguments): array
{
    try {
        $value = $operation(...$arguments);

        return [
            'status' => 'value',
            'type' => get_debug_type($value),
            'value' => match (true) {
                is_int($value) => (string) $value,
                is_float($value) => sprintf('%.17g', $value),
                is_bool($value) => $value,
                default => get_debug_type($value),
            },
        ];
    } catch (\Throwable $exception) {
        return [
            'status' => 'exception',
            'class' => $exception::class,
            'message' => $exception->getMessage(),
        ];
    }
}

$subtraction = new SubtractionMethod();
$average = new AverageCalculation();
$division = new DivisionMethod();

$observations = [
    'phpVersion' => PHP_VERSION,
    'phpIntSize' => PHP_INT_SIZE,
    'phpIntMin' => (string) PHP_INT_MIN,
    'phpIntMax' => (string) PHP_INT_MAX,
    'subtraction_basic' => observe([$subtraction, 'sub'], [7, 3]),
    'subtraction_underflow_return_type' => observe([$subtraction, 'sub'], [PHP_INT_MIN, 1]),
    'subtraction_underflow_untyped' => observe([$subtraction, 'subWithoutReturnType'], [PHP_INT_MIN, 1]),
    'subtraction_overflow_untyped' => observe([$subtraction, 'subWithoutReturnType'], [PHP_INT_MAX, -1]),
    'subtraction_strict_string_arguments' => observe([$subtraction, 'sub'], ['7', '3']),
    'average_basic' => observe([$average, 'average'], [4, 6]),
    'average_overflow_sum_fits_average' => observe([$average, 'average'], [PHP_INT_MAX, PHP_INT_MAX]),
    'average_overflow_untyped' => observe([$average, 'averageWithoutReturnType'], [PHP_INT_MAX, PHP_INT_MAX]),
    'division_basic' => observe([$division, 'divide'], [7, 2]),
    'division_by_zero' => observe([$division, 'divide'], [1, 0]),
    'division_min_by_negative_one' => observe([$division, 'divide'], [PHP_INT_MIN, -1]),
];

echo json_encode($observations, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
