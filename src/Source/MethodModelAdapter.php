<?php

declare(strict_types=1);

namespace Pest\Formal\Source;

use Pest\Formal\Contract\MethodContract;

/**
 * Explicit model adapter boundary. When automatic source translation is not
 * approved, a user or fixture maps a method source to a hand-written model
 * contract instead of treating extracted source as proof evidence.
 */
interface MethodModelAdapter
{
    public function adapt(MethodSource $source): MethodContract;
}
