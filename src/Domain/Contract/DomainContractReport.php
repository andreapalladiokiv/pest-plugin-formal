<?php

declare(strict_types=1);

namespace Pest\Formal\Domain\Contract;

/**
 * @api
 */
final readonly class DomainContractReport
{
    /**
     * @param  list<DomainDiagnostic>  $diagnostics
     * @param  array<string, ResolvedType>  $parameters
     */
    public function __construct(
        public string $class,
        public string $method,
        public array $diagnostics,
        public array $parameters = [],
        public ?ResolvedType $result = null,
        public int $clauseCount = 0,
    ) {}

    public function target(): string
    {
        return $this->class . '::' . $this->method;
    }

    public function isValid(): bool
    {
        return $this->diagnostics === [];
    }

    public function assertValid(): void
    {
        if (! $this->isValid()) {
            throw new DomainContractViolation($this);
        }
    }

    public function describe(): string
    {
        $lines = ["Domain contract {$this->target()}", 'Clauses checked: ' . $this->clauseCount];

        if ($this->parameters !== []) {
            $lines[] = 'Parameters: ' . implode(', ', array_map(
                static fn(string $name, ResolvedType $type): string => "\${$name}: {$type->describe()}",
                array_keys($this->parameters),
                array_values($this->parameters),
            ));
        }

        if ($this->result !== null) {
            $lines[] = 'Result: ' . $this->result->describe();
        }

        if ($this->diagnostics === []) {
            $lines[] = 'Status: valid';

            return implode("\n", $lines);
        }

        $lines[] = 'Status: invalid (' . count($this->diagnostics) . ' diagnostic(s))';

        foreach ($this->diagnostics as $diagnostic) {
            $lines[] = '  - ' . $diagnostic->describe();
        }

        return implode("\n", $lines);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'class' => $this->class,
            'method' => $this->method,
            'valid' => $this->isValid(),
            'clauseCount' => $this->clauseCount,
            'parameters' => array_map(static fn(ResolvedType $type): string => $type->describe(), $this->parameters),
            'result' => $this->result?->describe(),
            'diagnostics' => array_map(static fn(DomainDiagnostic $diagnostic): array => $diagnostic->toArray(), $this->diagnostics),
        ];
    }
}
