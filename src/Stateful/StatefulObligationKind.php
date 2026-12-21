<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

enum StatefulObligationKind: string
{
    case Base = 'base';
    case Preservation = 'preservation';
}
