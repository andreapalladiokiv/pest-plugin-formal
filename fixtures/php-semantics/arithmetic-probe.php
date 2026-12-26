<?php

declare(strict_types=1);

/**
 * Native PHP arithmetic probe used by the formal boundary comparisons.
 *
 * Reads a JSON list of {operation, left, right} decimal-integer cases from
 * the file path in argv[1] (or STDIN when omitted), executes real PHP 8.4
 * arithmetic in this subprocess and prints one JSON observation per case.
 * Both operands must fit the native signed integer range; the probe never
 * coerces floats or numeric strings.
 */

/**
 * @return list<array{operation: string, left: string, right: string}>
 */
function readCases(string $input): array
{
    try {
        $decoded = json_decode($input, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new InvalidArgumentException('Invalid probe JSON: ' . $exception->getMessage(), 0, $exception);
    }

    if (! is_array($decoded)) {
        throw new InvalidArgumentException('Probe input must be a JSON array of cases or a replayable discrepancy report.');
    }

    if (! array_is_list($decoded)) {
        if (isset($decoded['replayCases']) && is_array($decoded['replayCases'])) {
            $decoded = $decoded['replayCases'];
        } elseif (isset($decoded['cases']) && is_array($decoded['cases'])) {
            $decoded = $decoded['cases'];
        } else {
            throw new InvalidArgumentException('Probe input object must contain a replayCases or cases array.');
        }

        if (! array_is_list($decoded)) {
            throw new InvalidArgumentException('Probe replay cases must be a JSON array.');
        }
    }

    $cases = [];

    foreach ($decoded as $index => $case) {
        if (! is_array($case)) {
            throw new InvalidArgumentException("Case {$index} must be an object.");
        }

        foreach (['operation', 'left', 'right'] as $field) {
            if (! array_key_exists($field, $case) || ! is_string($case[$field])) {
                throw new InvalidArgumentException("Case {$index}.{$field} must be a string.");
            }
        }

        $operation = $case['operation'];

        if (! in_array($operation, ['add', 'subtract', 'multiply', 'intdiv'], true)) {
            throw new InvalidArgumentException("Case {$index} has unsupported operation: {$operation}");
        }

        $cases[] = [
            'operation' => $operation,
            'left' => parseOperand($case['left'], "{$index}.left"),
            'right' => parseOperand($case['right'], "{$index}.right"),
        ];
    }

    return $cases;
}

function parseOperand(string $value, string $field): string
{
    if (preg_match('/^-?(?:0|[1-9][0-9]*)$/', $value) !== 1) {
        throw new InvalidArgumentException("Field {$field} must be a decimal integer string, got: {$value}");
    }

    $decoded = (int) $value;

    if ((string) $decoded !== $value) {
        throw new InvalidArgumentException("Field {$field} is outside the native PHP integer range: {$value}");
    }

    return $value;
}

/**
 * @return array<string, mixed>
 */
function observeNative(string $operation, string $leftDecimal, string $rightDecimal): array
{
    $left = (int) $leftDecimal;
    $right = (int) $rightDecimal;
    $base = [
        'operation' => $operation,
        'left' => $leftDecimal,
        'right' => $rightDecimal,
        'phpVersion' => PHP_VERSION,
        'phpIntSize' => PHP_INT_SIZE,
        'phpIntMin' => (string) PHP_INT_MIN,
        'phpIntMax' => (string) PHP_INT_MAX,
    ];

    try {
        $value = match ($operation) {
            'add' => $left + $right,
            'subtract' => $left - $right,
            'multiply' => $left * $right,
            'intdiv' => intdiv($left, $right),
            default => throw new InvalidArgumentException("Unsupported operation: {$operation}"),
        };

        $encoded = match (true) {
            is_int($value) => (string) $value,
            is_float($value) => sprintf('%.17g', $value),
            default => (string) $value,
        };

        return $base + [
            'status' => 'value',
            'type' => get_debug_type($value),
            'value' => $encoded,
        ];
    } catch (Throwable $exception) {
        return $base + [
            'status' => 'exception',
            'class' => $exception::class,
            'message' => $exception->getMessage(),
        ];
    }
}

try {
    if (isset($_SERVER['argv'][1]) && is_string($_SERVER['argv'][1])) {
        $input = file_get_contents($_SERVER['argv'][1]);

        if ($input === false) {
            throw new RuntimeException('Unable to read case file: ' . $_SERVER['argv'][1]);
        }
    } else {
        $input = stream_get_contents(STDIN);

        if ($input === false) {
            throw new RuntimeException('Unable to read STDIN.');
        }
    }

    $cases = readCases($input);
    $observations = array_map(
        static fn(array $case): array => observeNative($case['operation'], $case['left'], $case['right']),
        $cases,
    );

    echo json_encode($observations, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class . ': ' . $exception->getMessage() . "\n");
    exit(2);
}
