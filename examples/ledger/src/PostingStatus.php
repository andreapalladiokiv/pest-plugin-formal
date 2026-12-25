<?php

declare(strict_types=1);

namespace Example\Ledger;

enum PostingStatus: string
{
    case Posted = 'posted';
    case DeclinedDuplicate = 'declined_duplicate';
    case DeclinedInvalidId = 'declined_invalid_id';
    case DeclinedInvalidAmount = 'declined_invalid_amount';
    case DeclinedSameAccount = 'declined_same_account';
}
