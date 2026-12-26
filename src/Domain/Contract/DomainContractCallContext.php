<?php

declare(strict_types=1);

namespace Pest\Formal\Domain\Contract;

use Pest\Formal\Contract\ContractClauseKind;

/**
 * Method-signature context for resolving result-call notation in domain
 * contract attributes.
 *
 * @internal
 */
final readonly class DomainContractCallContext
{
    /**
     * @param  list<string>  $parameterNames
     * @param  list<?ResolvedType>  $parameterTypes
     */
    public function __construct(
        public ContractClauseKind $kind,
        public string $methodName,
        public array $parameterNames,
        public ?ResolvedType $resultType,
        public array $parameterTypes = [],
        public bool $isStatic = false,
        public string $contractClass = '',
        public bool $contractIsEnum = false,
        public ?string $constantClass = null,
    ) {}

    public function isInvariant(): bool
    {
        return $this->kind === ContractClauseKind::Invariant;
    }

    public function isConstructor(): bool
    {
        return strcasecmp($this->methodName, '__construct') === 0;
    }
}
