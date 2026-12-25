<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain;

use Pest\Formal\Contract\Requires;

trait PositiveTraitContract
{
    #[Requires('0 <= $a')]
    public function positiveTrait(int $a): bool
    {
        return $a >= 0;
    }
}
