<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Domain\FiniteEnum;
use Pest\Formal\Domain\ValueObjectMapping;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Expression\ThisExpression;
use ReflectionClass;

/**
 * Describes the receiver object a method contract's `$this` refers to. Static
 * methods have no receiver. Enum methods receive an enum case; class methods
 * receive an instance built through the explicit mapping when registered or
 * through reflection fields for the class itself.
 *
 * @internal
 */
final readonly class ContractReceiver
{
    private function __construct(
        public string $class,
        public bool $isEnum,
        public ?ValueObjectMapping $mapping,
        public bool $explicitMapping,
    ) {}

    public static function forContract(MethodContract $contract, ?ValueObjectMappingRegistry $mappings): ?self
    {
        if ($contract->methodIsStatic || $contract->isConstructor) {
            return null;
        }

        return self::forClass($contract->source->className, $mappings);
    }

    public static function forClass(string $class, ?ValueObjectMappingRegistry $mappings): ?self
    {
        $normalized = ltrim(trim($class), '\\');

        if ($normalized === '' || (! class_exists($normalized) && ! enum_exists($normalized))) {
            return null;
        }

        if (enum_exists($normalized)) {
            return new self(
                class: FiniteEnum::fromClass($normalized)->class,
                isEnum: true,
                mapping: null,
                explicitMapping: false,
            );
        }

        $reflection = new ReflectionClass($normalized);
        $class = $reflection->getName();
        $explicit = $mappings?->mapping($class);

        if ($explicit !== null) {
            return new self($class, false, $explicit, true);
        }

        $synthetic = ContractValueObjects::syntheticMapping($class);

        return $synthetic === null ? null : new self($class, false, $synthetic, false);
    }

    public function hasFields(): bool
    {
        return $this->mapping !== null && $this->mapping->fields !== [];
    }

    public function isNontrivial(): bool
    {
        return $this->isEnum || $this->hasFields();
    }

    /**
     * @return list<string>
     */
    public function fieldNames(): array
    {
        return $this->mapping?->fieldNames() ?? [];
    }

    public function sampleKey(): string
    {
        return ThisExpression::ASSIGNMENT_KEY;
    }

    public function toModelValue(mixed $normalizedValue, ?ValueObjectMappingRegistry $registry): mixed
    {
        if ($this->isEnum) {
            return ContractSampleNormalizer::normalizeEnum($normalizedValue, $this->class, 'Sample receiver $this');
        }

        return ContractSampleNormalizer::normalizeValueObject(
            $this->class,
            $normalizedValue,
            $registry,
            'Sample receiver $this',
        );
    }

    public function printable(mixed $modelValue): string
    {
        return ContractSampleNormalizer::printable($modelValue);
    }
}
