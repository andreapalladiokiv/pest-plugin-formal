<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Expression\ExpressionCanonicalizer;
use Pest\Formal\Source\MethodSource;

/**
 * Shared representation of requires/ensures method contracts, independent of
 * whether clauses were discovered from Pest closures or PHP attributes.
 *
 * @api
 */
final readonly class MethodContract
{
    /**
     * @param  list<ContractParameter>  $parameters
     * @param  list<ContractClause>  $requires
     * @param  list<ContractClause>  $ensures
     * @param  list<ContractSource>  $sources
     * @param  list<ClassInvariant>  $invariants
     */
    public function __construct(
        public MethodSource $source,
        public array $parameters,
        public ContractResult $result,
        public array $requires,
        public array $ensures,
        public array $sources = [],
        public bool $methodIsStatic = false,
        public bool $isConstructor = false,
        public array $invariants = [],
    ) {
        $seen = [];

        foreach ($parameters as $parameter) {
            if (isset($seen[$parameter->name])) {
                throw new \InvalidArgumentException("Duplicate contract parameter: {$parameter->name}");
            }

            $seen[$parameter->name] = true;
        }
    }

    public function target(): string
    {
        return $this->source->target();
    }

    /**
     * @return list<ContractClause>
     */
    public function clauses(): array
    {
        return [...$this->requires, ...$this->ensures];
    }

    public function hasDeclarations(): bool
    {
        return $this->clauses() !== [];
    }

    public function isModelOnly(): bool
    {
        return ! $this->hasDeclarations();
    }

    /**
     * Source-independent semantic fingerprint of the method contract. It is
     * equal for equivalent Pest and attribute declarations.
     */
    public function fingerprint(): string
    {
        $parameters = implode(',', array_map(
            static fn(ContractParameter $parameter): string => $parameter->name . ':' . $parameter->describeType(),
            $this->parameters,
        ));
        $requires = $this->canonicalClauses($this->requires);
        $ensures = $this->canonicalClauses($this->ensures);
        $invariants = array_map(
            static fn(ClassInvariant $invariant): string => $invariant->declaringClass . '|' . $invariant->canonical(),
            $this->invariants,
        );
        sort($invariants, SORT_STRING);

        return hash('sha256', implode("\n", [
            'pest-formal-contract/v1',
            'method=' . $this->source->className . '::' . $this->source->methodName,
            'constructor=' . ($this->isConstructor ? 'true' : 'false'),
            'parameters=' . $parameters,
            'result=' . $this->result->describeType(),
            'requires=' . implode(';', $requires),
            'ensures=' . implode(';', $ensures),
            'invariants=' . implode(';', $invariants),
        ]));
    }

    public function equalsSemantically(self $other): bool
    {
        return $this->fingerprint() === $other->fingerprint();
    }

    /**
     * @return list<string>
     */
    public function assumptions(): array
    {
        return array_map(
            static fn(ContractClause $clause): string => $clause->format(),
            $this->requires,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'method' => $this->target(),
            'fingerprint' => $this->fingerprint(),
            'source' => [
                'file' => $this->source->file,
                'location' => $this->source->span->describe(),
                'methodFingerprint' => $this->source->fingerprint,
                'signatureHash' => $this->source->signatureHash,
                'bodyHash' => $this->source->bodyHash,
            ],
            'parameters' => array_map(
                static fn(ContractParameter $parameter): array => [
                    'name' => $parameter->name,
                    'type' => $parameter->type->value,
                    'enumClass' => $parameter->enumClass,
                    'valueObjectClass' => $parameter->valueObjectClass,
                    'location' => $parameter->span->describe(),
                ],
                $this->parameters,
            ),
            'result' => [
                'type' => $this->result->type->value,
                'enumClass' => $this->result->enumClass,
                'valueObjectClass' => $this->result->valueObjectClass,
                'location' => $this->result->span->describe(),
            ],
            'requires' => array_map(static fn(ContractClause $clause): array => $clause->toArray(), $this->requires),
            'ensures' => array_map(static fn(ContractClause $clause): array => $clause->toArray(), $this->ensures),
            'sources' => array_map(static fn(ContractSource $source): string => $source->value, $this->sources),
            'constructor' => $this->isConstructor,
            'invariants' => array_map(static fn(ClassInvariant $invariant): array => $invariant->toArray(), $this->invariants),
        ];
    }

    public function describe(): string
    {
        $lines = [
            "Method: {$this->target()}",
            "Source: {$this->source->file}:{$this->source->span->startLine}:{$this->source->span->startColumn}",
            'Contract fingerprint: ' . $this->fingerprint(),
            'Declaration sources: ' . ($this->sources === [] ? '(none; model-only path)' : implode(', ', array_map(static fn(ContractSource $source): string => $source->value, $this->sources))),
            'Parameters:',
            ...array_map(static fn(ContractParameter $parameter): string => '  - ' . $parameter->describe(), $this->parameters),
            'Result: ' . $this->result->describe(),
            'Requires:',
        ];

        if ($this->requires === []) {
            $lines[] = '  (none)';
        } else {
            foreach ($this->requires as $clause) {
                $lines[] = '  - ' . $clause->describe();
            }
        }

        $lines[] = 'Ensures:';

        if ($this->ensures === []) {
            $lines[] = '  (none)';
        } else {
            foreach ($this->ensures as $clause) {
                $lines[] = '  - ' . $clause->describe();
            }
        }

        if ($this->invariants !== []) {
            $lines[] = 'Invariants:';

            foreach ($this->invariants as $invariant) {
                $lines[] = '  - ' . $invariant->describe();
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param  list<ContractClause>  $clauses
     * @return list<string>
     */
    private function canonicalClauses(array $clauses): array
    {
        $canonical = array_map(
            static fn(ContractClause $clause): string => ExpressionCanonicalizer::canonical($clause->expression),
            $clauses,
        );
        sort($canonical, SORT_STRING);

        return $canonical;
    }
}
