<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

/**
 * @api
 */
final readonly class InvariantViolation
{
    public function __construct(
        public string $invariant,
        public ExploredTrace $trace,
        public mixed $state,
    ) {}

    public function describe(): string
    {
        $path = $this->trace->steps === []
            ? '<initial>'
            : implode(' -> ', array_map(
                static fn (ExploredStep $step): string => "{$step->command->name}({$step->outcome})",
                $this->trace->steps,
            ));

        return "Invariant {$this->invariant} violated after trace: {$path}";
    }
}
