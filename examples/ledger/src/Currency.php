<?php

declare(strict_types=1);

namespace Example\Ledger;

enum Currency: string
{
    case USD = 'USD';
    case EUR = 'EUR';
}
