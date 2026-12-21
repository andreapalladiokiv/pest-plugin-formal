<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

enum ContractSource: string
{
    case Pest = 'pest';
    case Attribute = 'attribute';
}
