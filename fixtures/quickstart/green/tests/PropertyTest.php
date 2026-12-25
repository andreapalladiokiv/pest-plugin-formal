<?php

declare(strict_types=1);

use function Pest\Formal\integer;
use function Pest\Formal\prove;

prove('an accepted refund preserves the captured amount limit')
    ->forAll(
        captured: integer(),
        refunded: integer(),
        amount: integer(),
    )
    ->assuming(
        fn ($captured, $refunded, $amount) =>
            0 <= $refunded && $refunded <= $captured
            && 0 < $amount && $amount <= $captured - $refunded
    )
    ->that(
        fn ($captured, $refunded, $amount) =>
            $refunded + $amount <= $captured
    );
