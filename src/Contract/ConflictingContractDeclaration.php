<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use RuntimeException;

/**
 * @api
 */
final class ConflictingContractDeclaration extends RuntimeException
{
    /**
     * @param  list<ContractClause>  $pestClauses
     * @param  list<ContractClause>  $attributeClauses
     */
    public function __construct(
        public readonly string $method,
        public readonly ContractClauseKind $kind,
        public readonly array $pestClauses,
        public readonly array $attributeClauses,
    ) {
        parent::__construct(sprintf(
            'Conflicting %s declarations for %s: Pest declares [%s], attributes declare [%s].',
            $kind->value,
            $method,
            self::summarize($pestClauses),
            self::summarize($attributeClauses),
        ));
    }

    public function describe(): string
    {
        $lines = [
            "Conflicting contract declaration for {$this->method} ({$this->kind->value})",
            'Pest declarations:',
            ...array_map(static fn(ContractClause $clause): string => '  - ' . $clause->describe(), $this->pestClauses),
            'Attribute declarations:',
            ...array_map(static fn(ContractClause $clause): string => '  - ' . $clause->describe(), $this->attributeClauses),
        ];

        return implode("\n", $lines);
    }

    /**
     * @param  list<ContractClause>  $clauses
     */
    private static function summarize(array $clauses): string
    {
        if ($clauses === []) {
            return '(none)';
        }

        return implode('; ', array_map(
            static fn(ContractClause $clause): string => $clause->format() . ' at ' . $clause->span->format(),
            $clauses,
        ));
    }
}
