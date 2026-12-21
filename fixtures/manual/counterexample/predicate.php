<?php

declare(strict_types=1);

return function (int $captured, int $refunded, int $amount): bool {
    if (! ($refunded >= 0 && $refunded <= $captured && $amount > 0)) {
        return true;
    }

    return $refunded + $amount <= $captured;
};
