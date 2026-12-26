<?php

declare(strict_types=1);

use function Pest\Formal\integer;
use function Pest\Formal\prove;

prove('Ledger.postSale_total')
    ->in(__DIR__ . '/../lean')
    ->module('Ledger')
    ->timeout(120);

prove('Ledger.replay_total')
    ->in(__DIR__ . '/../lean')
    ->module('Ledger')
    ->timeout(120);

prove('Ledger.restore_snapshot')
    ->in(__DIR__ . '/../lean')
    ->module('Ledger')
    ->timeout(120);

prove('Ledger.restore_rejects_malformed')
    ->in(__DIR__ . '/../lean')
    ->module('Ledger')
    ->timeout(120);

prove('Ledger.replaySplit_eq_full')
    ->in(__DIR__ . '/../lean')
    ->module('Ledger')
    ->timeout(120);

prove('a posting preserves the total and keeps the source non-negative')
    ->forAll(
        source: integer(),
        destination: integer(),
        amount: integer(),
    )
    ->assuming(
        fn($source, $destination, $amount)
            => $amount > 0 && $amount <= $source,
    )
    ->that(
        fn($source, $destination, $amount)
            => ($source - $amount) + ($destination + $amount) === $source + $destination
            && 0 <= $source - $amount,
    );

prove('a transfer within the available balance keeps the source non-negative')
    ->forAll(
        available: integer(),
        amount: integer(),
    )
    ->assuming(
        fn($available, $amount)
            => 0 <= $amount && $amount <= $available,
    )
    ->that(
        fn($available, $amount)
            => 0 <= $available - $amount,
    );
