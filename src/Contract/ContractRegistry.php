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

    /** @var array<string, string> */
    private array $receivers = [];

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

    public function setReceiver(string $class, string $method, string $parameterName): void
    {
        $name = ltrim(trim($parameterName), '$');

        if ($name === '') {
            throw new \InvalidArgumentException('Contract receiver parameter name must not be empty.');
        }

        if ($name === 'this') {
            throw new \InvalidArgumentException('Contract receiver parameter cannot be $this; choose another name and use it in the contract closures.');
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            throw new \InvalidArgumentException("Invalid contract receiver parameter name: {$parameterName}");
        }

        $this->receivers[$this->key($class, $method)] = $name;
    }

    public function receiverFor(string $class, string $method): ?string
    {
        return $this->receivers[$this->key($class, $method)] ?? null;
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
        $this->receivers = [];
    }

    private function key(string $class, string $method): string
    {
        return strtolower(ltrim($class, '\\')) . '::' . strtolower($method);
    }
}
