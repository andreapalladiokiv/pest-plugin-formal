<?php

declare(strict_types=1);

namespace PestFormalFixture\SelfVerification;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

final class SampleContract
{
    #[Requires('0 <= $b')]
    #[Ensures('$result <= $a')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}
