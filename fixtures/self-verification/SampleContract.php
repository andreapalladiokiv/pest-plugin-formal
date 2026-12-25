<?php

declare(strict_types=1);

namespace PestFormalFixture\SelfVerification;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

final class SampleContract
{
    #[Requires('$flag')]
    #[Ensures('false')]
    public function sub(bool $flag): bool
    {
        return $flag;
    }
}
