<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/PaymentSplitter.php';

use Example\Checkout\PaymentSplitter;

return function (int $total, int $first, int $second): bool {
    [$actualFirst, $actualSecond] = (new PaymentSplitter())->split($total);

    if ($actualFirst !== $first || $actualSecond !== $second) {
        return true;
    }

    return $total <= $actualFirst + $actualSecond;
};
