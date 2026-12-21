<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

/**
 * @api
 */
final readonly class ExploredTrace
{
    /**
     * @param  list<ExploredStep>  $steps
     */
    public function __construct(
        public string $initialStateName,
        public mixed $initialState,
        public array $steps,
    ) {}

    public function length(): int
    {
        return count($this->steps);
    }

    public function finalState(): mixed
    {
        if ($this->steps === []) {
            return $this->initialState;
        }

        return $this->steps[array_key_last($this->steps)]->state;
    }

    /**
     * @return list<StatefulCommand>
     */
    public function commands(): array
    {
        return array_map(static fn (ExploredStep $step): StatefulCommand => $step->command, $this->steps);
    }

    /**
     * @return list<string>
     */
    public function outcomes(): array
    {
        return array_map(static fn (ExploredStep $step): string => $step->outcome, $this->steps);
    }
}
