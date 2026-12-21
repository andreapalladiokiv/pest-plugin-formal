<?php

declare(strict_types=1);

namespace Pest\Formal\Lean;

/**
 * @api
 */
final class DiagnosticParser
{
    /**
     * Lake emits "error: path:line:column: message"; direct Lean emits
     * "path:line:column: error(code): message" or "...: error: message".
     */
    private const string PREFIXED_PATTERN = '/^(error|warning|info|information):\s+(.+?):(\d+):(\d+):\s*(.*)$/i';

    private const string SUFFIXED_PATTERN = '/^(.+?):(\d+):(\d+):\s*(error|warning|info|information)(?:\([^)]*\))?:\s*(.*)$/i';

    /**
     * @return list<Diagnostic>
     */
    public function parse(string $output): array
    {
        $diagnostics = [];
        /** @var array{DiagnosticSeverity, SourceLocation, string, list<string>}|null $current */
        $current = null;

        $flush = static function () use (&$diagnostics, &$current): void {
            if ($current === null) {
                return;
            }

            [$severity, $location, $raw, $lines] = $current;
            $diagnostics[] = new Diagnostic(
                severity: $severity,
                location: $location,
                message: trim(implode("\n", $lines)),
                raw: $raw,
            );
            $current = null;
        };

        $lines = preg_split('/\R/', $output);

        if ($lines === false) {
            $lines = [];
        }

        foreach ($lines as $line) {
            if (preg_match(self::PREFIXED_PATTERN, $line, $matches) === 1) {
                $flush();
                $current = [
                    DiagnosticSeverity::fromLean($matches[1]),
                    new SourceLocation($matches[2], (int) $matches[3], (int) $matches[4]),
                    $line,
                    [$matches[5]],
                ];

                continue;
            }

            if (preg_match(self::SUFFIXED_PATTERN, $line, $matches) === 1) {
                $flush();
                $current = [
                    DiagnosticSeverity::fromLean($matches[4]),
                    new SourceLocation($matches[1], (int) $matches[2], (int) $matches[3]),
                    $line,
                    [$matches[5]],
                ];

                continue;
            }

            if ($current !== null) {
                if (trim($line) === '' && $current[3] === []) {
                    continue;
                }

                if (str_starts_with(ltrim($line), 'trace:')) {
                    continue;
                }

                $current[3][] = $line;
            }
        }

        $flush();

        return $diagnostics;
    }
}
