<?php

declare(strict_types=1);

return function (int $captured, int $refunded, int $amount): bool {
    // Deliberately accepts the violating assignment: PHP diverges from model.
    return true;
};
