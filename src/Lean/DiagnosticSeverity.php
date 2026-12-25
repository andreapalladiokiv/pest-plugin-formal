<?php

declare(strict_types=1);

namespace Pest\Formal\Lean;

/**
 * @api
 */
enum DiagnosticSeverity: string
{
    case Error = 'error';
    case Warning = 'warning';
    case Information = 'information';

    public static function fromLean(string $severity): self
    {
        return match (strtolower($severity)) {
            'warning' => self::Warning,
            'info', 'information' => self::Information,
            default => self::Error,
        };
    }
}
