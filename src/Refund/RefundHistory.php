<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;
use JsonException;
use Pest\Formal\Refund\IntegerCodec;
use Pest\Formal\Stateful\HistoryCommand;
use Pest\Formal\Stateful\StatefulCommand;

/**
 * Replayable refund history loaded from or saved to disk. Keys and dependencies
 * are stable across shrinking; every dependency must name an earlier command.
  * @api
  */
final readonly class RefundHistory
{
    public const string FORMAT = 'pest-formal-refund-history';

    public const int VERSION = 1;

    /** @var list<HistoryCommand> */
    public readonly array $commands;

    /**
     * @param  array<HistoryCommand>  $commands
     */
    public function __construct(
        public readonly int $captured,
        array $commands,
        public readonly ?string $name = null,
    ) {
        if ($captured < 0) {
            throw new InvalidArgumentException('Refund history captured amount must be non-negative.');
        }

        $commands = array_values($commands);
        $this->validateCommands($commands);
        $this->commands = $commands;
    }

    public function initialState(): RefundState
    {
        return RefundMachine::initialState($this->captured);
    }

    /**
     * @return list<RefundStep>
     */
    public function steps(): array
    {
        $steps = [];

        foreach ($this->commands as $command) {
            $steps[] = new RefundStep(
                RefundMachine::requestFromCommand($command->command),
                Outcome::fromString($command->outcome),
            );
        }

        return $steps;
    }

    /**
     * @return list<StatefulCommand>
     */
    public function statefulCommands(): array
    {
        return array_map(static fn (HistoryCommand $command): StatefulCommand => $command->command, $this->commands);
    }

    /**
     * @param  array<HistoryCommand>  $commands
     */
    public function withCommands(array $commands): self
    {
        return new self($this->captured, array_values($commands), $this->name);
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_map(static fn (HistoryCommand $command): string => $command->key, $this->commands);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'history'): self
    {
        if (! isset($data['captured'], $data['commands']) || ! is_array($data['commands'])) {
            throw new InvalidArgumentException("Invalid refund history in {$field}.");
        }

        if (! array_key_exists('format', $data) || ! is_string($data['format']) || $data['format'] !== self::FORMAT) {
            throw new InvalidArgumentException("Missing or unsupported refund history format in {$field}.");
        }

        if (! array_key_exists('version', $data) || ! is_int($data['version']) || $data['version'] !== self::VERSION) {
            throw new InvalidArgumentException("Missing or unsupported refund history version in {$field}.");
        }

        $commands = [];

        foreach ($data['commands'] as $index => $command) {
            if (! is_array($command)) {
                throw new InvalidArgumentException("Invalid command at {$field}.commands[{$index}].");
            }

            $commands[] = HistoryCommand::fromArray($command, "{$field}.commands[{$index}]");
        }

        $name = isset($data['name']) && is_string($data['name']) ? $data['name'] : null;

        return new self(
            IntegerCodec::decode($data['captured'], "{$field}.captured"),
            $commands,
            $name,
        );
    }

    public static function fromJson(string $json): self
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid refund history JSON: '.$exception->getMessage(), 0, $exception);
        }

        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Refund history JSON must contain an object.');
        }

        return self::fromArray($decoded);
    }

    public static function fromFile(string $path): self
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException("Refund history file not found: {$path}");
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new InvalidArgumentException("Unable to read refund history file: {$path}");
        }

        return self::fromJson($contents);
    }

    /**
     * @return array{format: string, version: int, name?: string, captured: string, commands: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        $data = [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'captured' => IntegerCodec::encode($this->captured),
            'commands' => array_map(static fn (HistoryCommand $command): array => $command->toArray(), $this->commands),
        ];

        if ($this->name !== null) {
            $data['name'] = $this->name;
        }

        return $data;
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    }

    public function writeFile(string $path): void
    {
        $contents = $this->toJson();

        if (file_put_contents($path, $contents) === false) {
            throw new InvalidArgumentException("Unable to write refund history file: {$path}");
        }
    }

    /**
     * @param  list<mixed>  $commands
     */
    private function validateCommands(array $commands): void
    {
        $seenKeys = [];
        $earlierKeys = [];

        foreach ($commands as $index => $command) {
            if (! $command instanceof HistoryCommand) {
                throw new InvalidArgumentException("Refund history command at index {$index} must be a HistoryCommand.");
            }

            if (isset($seenKeys[$command->key])) {
                throw new InvalidArgumentException("Duplicate history command key: {$command->key}");
            }

            if ($command->command->name !== RefundMachine::COMMAND_SUBMIT) {
                throw new InvalidArgumentException("Unsupported refund command {$command->command->name} at history command {$command->key}.");
            }

            $id = $command->command->arguments['id'] ?? null;
            $amount = $command->command->arguments['amount'] ?? null;

            if (! is_int($id) || ! is_int($amount) || $id <= 0) {
                throw new InvalidArgumentException("Refund command {$command->key} requires positive integer id and integer amount.");
            }

            Outcome::fromString($command->outcome);
            $this->validateDependencies($command, $earlierKeys);
            $seenKeys[$command->key] = true;
            $earlierKeys[$command->key] = true;
        }
    }

    /**
     * @param  array<string, true>  $earlierKeys
     */
    private function validateDependencies(HistoryCommand $command, array $earlierKeys): void
    {
        foreach ($command->dependsOn as $dependency) {
            if (! isset($earlierKeys[$dependency])) {
                throw new InvalidArgumentException("History command {$command->key} depends on missing or later command {$dependency}.");
            }
        }
    }
}
