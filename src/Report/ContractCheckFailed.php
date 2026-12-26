<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

use PHPUnit\Framework\AssertionFailedError;

/**
 * Raised when a contract report fails. For a concrete failed evidence item,
 * `$evidence` is that item. When a report contains no failed evidence but also
 * no qualifying method-contract evidence (for example only property or
 * model-only evidence), `$evidence` is null and the message explains what is
 * missing instead of presenting successful evidence as a failure.
 *
 * @api
 */
final class ContractCheckFailed extends AssertionFailedError
{
    public function __construct(
        public readonly ?ContractEvidence $evidence = null,
        ?string $message = null,
    ) {
        parent::__construct($message ?? $evidence?->describe() ?? 'Contract check failed.');
    }
}
