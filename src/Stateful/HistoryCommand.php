<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

use InvalidArgumentException;

/**
 * A command recorded in a replayable history. `dependsOn` names earlier
 * command keys that must stay in the history, so shrinking cannot remove a
 * dependency needed by a later step.
  * @api
  */
final readonly class HistoryCommand
{
    /** @var list<string> */
    public readonly array $dependsOn;

    /**
     * @param  list<mixed>  $dependsOn
     */
    public function __construct(
        public string $key,
        public StatefulCommand $command,
        public string $outcome,
        array $dependsOn = [],
    ) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/', $key) !== 1) {
            throw new InvalidArgumentException("Invalid history command key: {$key}");
        }

        if (trim($outcome) === '') {
            throw new InvalidArgumentException("History command {$key} requires an outcome.");
        }

        $seen = [];
        $resolvedDependencies = [];

        foreach ($dependsOn as $dependency) {
            if (! is_string($dependency) || $dependency === '') {
                throw new InvalidArgumentException("History command {$key} has an invalid dependency.");
            }

            if ($dependency === $key) {
                throw new InvalidArgumentException("History command {$key} cannot depend on itself.");
            }

            if (isset($seen[$dependency])) {
                throw new InvalidArgumentException("History command {$key} has duplicate dependency {$dependency}.");
            }

            $seen[$dependency] = true;
            $resolvedDependencies[] = $dependency;
        }

        $this->dependsOn = $resolvedDependencies;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'command'): self
    {
        if (! isset($data['key'], $data['command'], $data['outcome']) || ! is_string($data['key']) || ! is_array($data['command']) || ! is_string($data['outcome'])) {
            throw new InvalidArgumentException("Invalid history command in {$field}.");
        }

        $dependencies = $data['dependencies'] ?? $data['dependsOn'] ?? [];

        if (! is_array($dependencies)) {
            throw new InvalidArgumentException("History command dependencies in {$field} must be an array.");
        }

        $resolved = [];

        foreach ($dependencies as $dependency) {
            if (! is_string($dependency)) {
                throw new InvalidArgumentException("History command dependencies in {$field} must be strings.");
            }

            $resolved[] = $dependency;
        }

        return new self(
            $data['key'],
            StatefulCommand::fromArray($data['command'], "{$field}.command"),
            $data['outcome'],
            $resolved,
        );
    }

    /**
     * @return array{key: string, command: array{name: string, arguments: array<string, mixed>}, outcome: string, dependencies: list<string>}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'command' => $this->command->toArray(),
            'outcome' => $this->outcome,
            'dependencies' => $this->dependsOn,
        ];
    }
}
