<?php

declare(strict_types=1);

namespace Example\Ledger;

enum Account: string
{
    case Cash = 'cash';
    case Receivable = 'receivable';
    case Revenue = 'revenue';
    case Suspense = 'suspense';
}
