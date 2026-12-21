<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain;

enum PaymentState: string
{
    case Pending = 'pending';
    case Authorized = 'authorized';
    case Captured = 'captured';
    case Refunded = 'refunded';
}

enum OtherState: string
{
    case Open = 'open';
    case Closed = 'closed';
}

enum ExtendedPaymentState: string
{
    case Pending = 'pending';
    case Authorized = 'authorized';
    case Captured = 'captured';
    case Refunded = 'refunded';
    case Chargeback = 'chargeback';
}
