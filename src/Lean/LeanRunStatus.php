<?php

declare(strict_types=1);

namespace Pest\Formal\Lean;

/**
 * @api
 */
enum LeanRunStatus: string
{
    case Success = 'success';
    case MissingToolchain = 'missing_toolchain';
    case ElaborationFailure = 'elaboration_failure';
    case Timeout = 'timeout';
    case DeclarationNotFound = 'declaration_not_found';
    case ProcessFailure = 'process_failure';
}
