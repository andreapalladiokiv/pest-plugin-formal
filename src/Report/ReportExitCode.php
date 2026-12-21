<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

/**
 * Stable CLI and report exit codes for verification runs.
 *
 * @api
 */
enum ReportExitCode: int
{
    case Success = 0;
    case VerificationFailed = 1;
    case UsageError = 2;
    case EmptySelection = 3;

    public function reportStatus(): string
    {
        return match ($this) {
            self::Success => 'passed',
            self::VerificationFailed => 'failed',
            self::UsageError => 'error',
            self::EmptySelection => 'empty',
        };
    }

    public function describe(): string
    {
        return match ($this) {
            self::Success => 'all required checks verified',
            self::VerificationFailed => 'one or more required checks failed',
            self::UsageError => 'invalid arguments, manifest or host configuration',
            self::EmptySelection => 'the selection matched no checks',
        };
    }
}
