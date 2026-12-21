<?php

declare(strict_types=1);

namespace Pest\Formal\Counterexample;

use PHPUnit\Framework\AssertionFailedError;

/**
 * @api
 */
final class CounterexampleReplayFailed extends AssertionFailedError
{
    public function __construct(public readonly CounterexampleReplayResult $result)
    {
        parent::__construct($result->describe());
    }
}
