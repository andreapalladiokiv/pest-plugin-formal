<?php

declare(strict_types=1);

namespace Pest\Formal\Smt;

use InvalidArgumentException;
use Pest\Formal\Expression\BigInteger;

/**
 * Parses Z3 `(get-value (...))` S-expressions into typed native assignments.
 */
final readonly class SmtValueParser
{
    /**
     * @param  array<string, string>  $symbols  name => SMT symbol
     * @param  array<string, string>  $types  name => Int|Bool
     * @return array<string, int|bool>
     */
    public function parse(string $output, array $symbols, array $types): array
    {
        $reverse = array_flip($symbols);
        $values = [];
        $offset = 0;
        $length = strlen($output);

        while ($offset < $length) {
            while ($offset < $length && ctype_space($output[$offset])) {
                $offset++;
            }

            if ($offset >= $length) {
                break;
            }

            $node = $this->parseAtomOrList($output, $offset);

            if (is_string($node)) {
                continue;
            }

            $this->collectPairs($node, $reverse, $values);
        }

        $assignments = [];

        foreach ($symbols as $name => $symbol) {
            if (! array_key_exists($name, $values)) {
                throw new InvalidArgumentException("Solver model omitted variable {$name} ({$symbol}).");
            }

            $raw = $values[$name];
            $expectedType = $types[$name];

            if ($expectedType === 'Bool') {
                if ($raw !== 'true' && $raw !== 'false') {
                    throw new InvalidArgumentException("Solver returned a non-Boolean value for {$name}.");
                }

                $assignments[$name] = $raw === 'true';
                continue;
            }

            $decimal = $this->integerToken($raw);

            try {
                $assignments[$name] = BigInteger::fromDecimal($decimal)->toInt($name);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
            }
        }

        return $assignments;
    }

    /**
     * @param  array<string, string>  $reverse
     * @param  array<string, mixed>  $values
     */
    private function collectPairs(mixed $node, array $reverse, array &$values): void
    {
        if (! is_array($node)) {
            return;
        }

        if (count($node) === 2 && is_string($node[0]) && isset($reverse[$node[0]])) {
            $values[$reverse[$node[0]]] = $node[1];

            return;
        }

        foreach ($node as $child) {
            $this->collectPairs($child, $reverse, $values);
        }
    }

    private function integerToken(mixed $raw): string
    {
        if (is_string($raw) && preg_match('/^-?[0-9]+$/', $raw) === 1) {
            return $raw;
        }

        if (is_array($raw) && count($raw) === 2 && $raw[0] === '-' && is_string($raw[1]) && ctype_digit($raw[1])) {
            return '-' . ltrim($raw[1], '0');
        }

        if (is_array($raw) && count($raw) === 2 && $raw[0] === '+' && is_string($raw[1]) && ctype_digit($raw[1])) {
            $digits = ltrim($raw[1], '0');

            return $digits === '' ? '0' : $digits;
        }

        throw new InvalidArgumentException('Solver returned a non-integer value for an Int variable.');
    }

    /**
     * @return string|list<mixed>
     */
    private function parseAtomOrList(string $input, int &$offset): string|array
    {
        $length = strlen($input);

        if ($input[$offset] === '(') {
            $offset++;
            $items = [];

            while (true) {
                while ($offset < $length && ctype_space($input[$offset])) {
                    $offset++;
                }

                if ($offset >= $length) {
                    throw new InvalidArgumentException('Unterminated S-expression in solver output.');
                }

                if ($input[$offset] === ')') {
                    $offset++;

                    return $items;
                }

                $items[] = $this->parseAtomOrList($input, $offset);
            }
        }

        if ($input[$offset] === ')') {
            throw new InvalidArgumentException('Unexpected closing parenthesis in solver output.');
        }

        $start = $offset;

        while ($offset < $length && ! ctype_space($input[$offset]) && $input[$offset] !== '(' && $input[$offset] !== ')') {
            $offset++;
        }

        return substr($input, $start, $offset - $start);
    }
}
