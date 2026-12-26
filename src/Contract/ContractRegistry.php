<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Closure;

/**
 * Process-local registry of Pest-declared method contracts. Attribute
 * declarations live on the target source and are discovered from AST nodes.
 *
 * @api
 */
final class ContractRegistry
{
    private static ?self $default = null;

    /** @var array<string, list<array{kind: ContractClauseKind, closure: Closure}>> */
    private array $declarations = [];

    public static function default(): self
    {
        return self::$default ??= new self();
    }

    public static function resetDefault(): void
    {
        self::$default = null;
    }

    public function addClause(string $class, string $method, ContractClauseKind $kind, Closure $closure): void
    {
        $this->declarations[$this->key($class, $method)][] = [
            'kind' => $kind,
            'closure' => $closure,
        ];
    }

    /**
     * @return list<array{kind: ContractClauseKind, closure: Closure}>
     */
    public function declarationsFor(string $class, string $method): array
    {
        return $this->declarations[$this->key($class, $method)] ?? [];
    }

    public function clear(): void
    {
        $this->declarations = [];
    }

    private function key(string $class, string $method): string
    {
        return strtolower(ltrim($class, '\\')) . '::' . strtolower($method);
    }
}
