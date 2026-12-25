<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

/**
 * @api
 */
final readonly class GeneratedValueObjectModel
{
    /**
     * @param  list<string>  $declarations  Fully qualified extension theorem declarations.
     * @param  array<string, string>  $leanFieldNames  Domain field names to Lean field identifiers.
     */
    public function __construct(
        public string $module,
        public string $namespace,
        public string $source,
        public string $rootType,
        public array $declarations,
        public array $leanFieldNames,
    ) {}

    public function declarationFor(string $type): string
    {
        foreach ($this->declarations as $declaration) {
            if (str_ends_with($declaration, ".{$type}.ext_eq")) {
                return $declaration;
            }
        }

        throw new \InvalidArgumentException("No extension theorem for value-object type {$type}.");
    }
}
