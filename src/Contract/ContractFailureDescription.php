<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

/**
 * Formats sampled-check failure records for evidence summaries and reports.
 *
 * @internal
 */
final class ContractFailureDescription
{
    /**
     * @param  array<string, mixed>  $failure
     */
    public static function summary(array $failure): string
    {
        $base = match ($failure['kind'] ?? null) {
            'php_error' => 'method call threw ' . (string) ($failure['error'] ?? $failure['problem'] ?? 'PHP error'),
            'return_type' => 'invalid result type: ' . (string) ($failure['problem'] ?? 'invalid result type')
                . (isset($failure['observed']) ? ' (observed ' . (string) $failure['observed'] . ')' : '')
                . (isset($failure['result']) ? ' (result ' . (string) $failure['result'] . ')' : ''),
            'postcondition' => sprintf(
                'postcondition %s failed at %s for result %s with assignments %s',
                (string) ($failure['clause'] ?? ''),
                (string) ($failure['clauseLocation'] ?? '(unknown location)'),
                (string) ($failure['result'] ?? ''),
                json_encode($failure['assignments'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ),
            'call_error' => (string) ($failure['error'] ?? 'extra method call failed'),
            'invariant' => (string) ($failure['problem'] ?? 'invariant violation')
                . (isset($failure['clause']) ? '; invariant ' . (string) $failure['clause'] : '')
                . (isset($failure['clauseLocation']) ? ' at ' . (string) $failure['clauseLocation'] : ''),
            default => 'unknown sample failure',
        };

        if (isset($failure['error']) && ($failure['kind'] ?? null) !== 'call_error') {
            $base .= ' (' . (string) $failure['error'] . ')';
        }

        if (isset($failure['receiver']) && is_string($failure['receiver']) && $failure['receiver'] !== '') {
            $base .= '; receiver ' . $failure['receiver'];
        }

        if (isset($failure['clause']) && ($failure['kind'] ?? null) !== 'postcondition') {
            $location = isset($failure['clauseLocation']) ? ' at ' . (string) $failure['clauseLocation'] : '';
            $base .= sprintf('; failed condition %s%s', (string) $failure['clause'], $location);
        }

        $calls = $failure['calls'] ?? null;

        if (is_array($calls) && $calls !== []) {
            $base .= '; calls: ' . self::calls($calls);
        }

        return $base;
    }

    /**
     * @param  array<array-key, mixed>  $calls
     */
    public static function calls(array $calls): string
    {
        $parts = [];

        foreach ($calls as $call) {
            if (! is_array($call)) {
                continue;
            }

            $arguments = $call['arguments'] ?? [];
            $argumentList = is_array($arguments)
                ? implode(', ', array_map(static fn(mixed $value): string => (string) $value, $arguments))
                : (string) $arguments;
            $outcome = isset($call['error'])
                ? 'error=' . (string) $call['error']
                : 'result=' . (string) ($call['result'] ?? '?');
            $kind = (string) ($call['kind'] ?? 'call');
            $name = (string) ($call['call'] ?? '');
            $parts[] = sprintf('%s %s(%s) => %s', $kind, $name, $argumentList, $outcome);
        }

        return implode('; ', $parts);
    }

}
