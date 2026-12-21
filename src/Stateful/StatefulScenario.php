<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

final readonly class StatefulScenario
{
    public function __construct(
        public string $name,
        public ExploredTrace $trace,
    ) {}
}
