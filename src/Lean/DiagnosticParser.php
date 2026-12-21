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

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $severity = null;
            $file = null;
            $lineNumber = null;
            $column = null;
            $message = null;

            if (preg_match(self::PREFIXED_PATTERN, $line, $matches) === 1) {
                $severity = DiagnosticSeverity::fromLean($matches[1]);
                $file = $matches[2];
                $lineNumber = (int) $matches[3];
                $column = (int) $matches[4];
                $message = $matches[5];
            } elseif (preg_match(self::SUFFIXED_PATTERN, $line, $matches) === 1) {
                $file = $matches[1];
                $lineNumber = (int) $matches[2];
                $column = (int) $matches[3];
                $severity = DiagnosticSeverity::fromLean($matches[4]);
                $message = $matches[5];
            }

            if ($severity !== null && $file !== null && $lineNumber !== null && $column !== null && $message !== null) {
                $flush();
                $current = [
                    $severity,
                    new SourceLocation($file, $lineNumber, $column),
                    $line,
                    [$message],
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
