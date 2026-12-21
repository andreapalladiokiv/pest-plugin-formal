<?php

declare(strict_types=1);

require_once __DIR__.'/../src/BuggyRoundingSplitter.php';

use Example\Checkout\BuggyRoundingSplitter;

/**
 * Concrete PHP predicate for the declared "installments cover the total"
 * property. It computes the actual splitter outcome for the candidate total.
 */
return function (int $total, int $first, int $second): bool {
    [$actualFirst, $actualSecond] = (new BuggyRoundingSplitter)->split($total);

    return $total <= $actualFirst + $actualSecond;
};
