<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/BuggyRoundingSplitter.php';

use Example\Checkout\BuggyRoundingSplitter;

/**
 * Concrete PHP predicate for the declared "installments cover the total"
 * property. It recomputes the splitter outcome for the candidate total and
 * requires the witness assignment to match those actual outputs before it
 * can confirm a violation. A mismatched witness is accepted (not confirmed
 * as a refutation) rather than discarding the assigned first/second values.
 */
return function (int $total, int $first, int $second): bool {
    [$actualFirst, $actualSecond] = (new BuggyRoundingSplitter())->split($total);

    if ($actualFirst !== $first || $actualSecond !== $second) {
        return true;
    }

    return $total <= $actualFirst + $actualSecond;
};
