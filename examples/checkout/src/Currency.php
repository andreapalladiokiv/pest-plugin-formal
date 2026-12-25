<?php

declare(strict_types=1);

namespace Example\Checkout;

enum Currency: string
{
    case USD = 'USD';
    case EUR = 'EUR';
}
