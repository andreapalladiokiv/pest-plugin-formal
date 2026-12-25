<?php

declare(strict_types=1);

namespace Example\Orders;

enum OrderAction: string
{
    case Reserve = 'reserve';
    case Pay = 'pay';
    case Ship = 'ship';
    case Deliver = 'deliver';
    case Cancel = 'cancel';
}
