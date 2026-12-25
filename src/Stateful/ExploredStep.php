<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

/**
 * @api
 */
final readonly class ExploredStep
{
    /**
     * @param  list<StatefulEvent>  $events
     */
    public function __construct(
        public StatefulCommand $command,
        public string $outcome,
        public array $events,
        public mixed $state,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'command' => $this->command->toArray(),
            'outcome' => $this->outcome,
            'events' => array_map(static fn (StatefulEvent $event): array => $event->toArray(), $this->events),
        ];
    }
}
