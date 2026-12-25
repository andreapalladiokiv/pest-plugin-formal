<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

/**
 * @api
 */
final readonly class StatefulTransition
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
}
