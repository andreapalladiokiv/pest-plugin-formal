<?php

declare(strict_types=1);

return function (int $captured, int $refunded, int $amount): bool {
    throw new TypeError('simulated PHP arithmetic failure');
};
