<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

/**
 * A replayable command and optional human hint attached to a report check.
 *
 * @api
 */
final readonly class ReplayHint
{
    public function __construct(
        public string $command,
        public ?string $hint = null,
    ) {}

    /**
     * @return array{command: string, hint: string|null}
     */
    public function toArray(): array
    {
        return [
            'command' => $this->command,
            'hint' => $this->hint,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $command = $data['command'] ?? null;
        $hint = $data['hint'] ?? null;

        if (! is_string($command) || $command === '' || ($hint !== null && ! is_string($hint))) {
            return null;
        }

        return new self($command, $hint);
    }
}
