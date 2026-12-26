<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use Closure;
use Pest\Formal\Expression\SourceSpan;
use PhpParser\Node;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeFinder;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;

/**
 * Validates an explicit immutable value-object mapping against the exact PHP
 * class source. Mutable fields, unmapped fields, type/coercion mismatches and
 * malformed signatures fail closed with a source location.
  * @api
  */
final class ValueObjectMappingValidator
{
    public function __construct(
        private readonly ClassSourceLocator $locator = new ClassSourceLocator(),
    ) {}

    /**
     * @param  list<FieldMapping>  $mappings
     */
    public function validate(
        string $class,
        array $mappings,
        ?string $factoryMethod = null,
        ?Closure $factoryClosure = null,
    ): ValueObjectMapping {
        $located = $this->locator->locate($class);
        $classNode = $located->classNode;

        if (! $classNode instanceof Class_) {
            throw new DomainDefinitionException(
                $located->span,
                "Value object {$class} source does not contain a class declaration.",
            );
        }

        if (! class_exists($class)) {
            throw new DomainDefinitionException(
                $located->span,
                "Value object {$class} is not a loadable class.",
            );
        }

        $reflection = new ReflectionClass($class);

        if ($classNode->extends !== null) {
            throw new DomainDefinitionException(
                $located->span,
                "Value object {$class} extends {$classNode->extends->toString()}; inherited state is not supported by explicit value-object mappings because structural equality must cover every field.",
            );
        }

        if (! $classNode->isFinal()) {
            throw new DomainDefinitionException(
                $located->span,
                "Value object {$class} must be a final class so its immutable field set cannot be subclassed.",
            );
        }

        $readonlyClass = $classNode->isReadonly();
        $properties = [];
        $constructorParams = [];
        $constructorNode = null;

        foreach ($classNode->stmts as $statement) {
            if ($statement instanceof TraitUse) {
                $stateTraits = [];

                foreach ($statement->traits as $trait) {
                    $contributor = $this->traitStateContributor(ltrim($trait->toString(), '\\'));

                    if ($contributor !== null) {
                        $stateTraits[] = $contributor;
                    }
                }

                if ($stateTraits !== []) {
                    $traitNames = implode(', ', array_unique($stateTraits));

                    throw new DomainDefinitionException(
                        $this->locator->nodeSpan($located, $statement),
                        "Value object {$class} uses trait {$traitNames}; trait state is not supported by explicit value-object mappings because structural equality must cover every field.",
                    );
                }

                continue;
            }

            if ($statement instanceof Property) {
                $propertySpan = $this->locator->nodeSpan($located, $statement);

                if ($statement->isStatic()) {
                    continue;
                }

                foreach ($statement->props as $propertyItem) {
                    $name = $propertyItem->name->toString();
                    $readonly = $readonlyClass || $statement->isReadonly();

                    if (! $readonly) {
                        if (! $statement->isPrivate() || $this->propertyMutatedOutsideConstructor($classNode, $name)) {
                            throw new DomainDefinitionException(
                                $propertySpan,
                                "Mutable field \${$name} on {$class} is not readonly; value objects reject mutable fields.",
                            );
                        }
                    }

                    if ($statement->type === null) {
                        throw new DomainDefinitionException(
                            $propertySpan,
                            "Field \${$name} on {$class} has no declared type; implicit conversions outside the mapping are rejected.",
                        );
                    }

                    $type = $this->declaredType($located, $statement->type, $class);
                    $properties[$name] = [
                        'name' => $name,
                        'span' => $propertySpan,
                        'typeSpan' => $type['span'],
                        'type' => $type,
                    ];
                }

                continue;
            }

            if ($statement instanceof ClassMethod && strtolower($statement->name->toString()) === '__construct') {
                $constructorNode = $statement;

                foreach ($statement->getParams() as $param) {
                    if (! $param->var instanceof Node\Expr\Variable || ! is_string($param->var->name)) {
                        throw new DomainDefinitionException(
                            $this->locator->nodeSpan($located, $param),
                            'Only simple named constructor parameters are supported by explicit value-object mappings.',
                        );
                    }

                    $name = $param->var->name;
                    $paramSpan = $this->locator->nodeSpan($located, $param);
                    $promoted = $param->flags !== 0;

                    if ($param->byRef || $param->variadic) {
                        throw new DomainDefinitionException(
                            $paramSpan,
                            "Constructor parameter \${$name} must not be passed by reference or be variadic.",
                        );
                    }

                    if ($param->type === null) {
                        throw new DomainDefinitionException(
                            $paramSpan,
                            "Constructor parameter \${$name} has no declared type; implicit conversions outside the mapping are rejected.",
                        );
                    }

                    $type = $this->declaredType($located, $param->type, $class);

                    if ($promoted) {
                        $readonly = $readonlyClass || $param->isReadonly();

                        if (! $readonly) {
                            throw new DomainDefinitionException(
                                $paramSpan,
                                "Mutable promoted field \${$name} on {$class} is not readonly; value objects reject mutable fields.",
                            );
                        }

                        $properties[$name] = [
                            'name' => $name,
                            'span' => $paramSpan,
                            'typeSpan' => $type['span'],
                            'type' => $type,
                            'promoted' => true,
                            'optional' => $param->default !== null,
                        ];
                    } else {
                        $constructorParams[$name] = [
                            'name' => $name,
                            'span' => $paramSpan,
                            'type' => $type,
                            'hasDefault' => $param->default !== null,
                        ];
                    }
                }
            }
        }

        unset($constructorNode);

        $seenFields = [];
        $seenProperties = [];
        $mappedProperties = [];
        $fields = [];

        foreach ($mappings as $mapping) {
            if (isset($seenFields[$mapping->name])) {
                throw new DomainDefinitionException(
                    $mapping->span,
                    "Duplicate explicit mapping for field {$mapping->name} on {$class}.",
                );
            }

            $seenFields[$mapping->name] = true;

            if (isset($seenProperties[$mapping->property])) {
                throw new DomainDefinitionException(
                    $mapping->span,
                    "Property \${$mapping->property} on {$class} is mapped more than once.",
                );
            }

            $seenProperties[$mapping->property] = true;

            if (! isset($properties[$mapping->property])) {
                $available = implode(', ', array_keys($properties));
                throw new DomainDefinitionException(
                    $mapping->span,
                    "Mapped field {$mapping->name} refers to unknown property \${$mapping->property} on {$class}; mapped properties: "
                    . ($available === '' ? '(none)' : $available) . '.',
                );
            }

            $property = $properties[$mapping->property];
            $allowCanonicalString = $mapping->type->kind === MappedTypeKind::Integer && $mapping->accessor !== null;
            $this->assertTypeMatches(
                $mapping->type,
                $property['type'],
                $property['typeSpan'],
                $mapping->name,
                $class,
                $allowCanonicalString,
            );

            if ($mapping->accessor !== null) {
                $this->assertAccessorMatches($reflection, $mapping, $class, $allowCanonicalString);
            }

            $mappedProperties[$mapping->property] = true;
            $fields[] = new ValueObjectField(
                name: $mapping->name,
                property: $mapping->property,
                type: $mapping->type,
                span: $property['span'],
                mappingSpan: $mapping->span,
                declaredPhpType: $property['type']['label'],
                accessor: $mapping->accessor,
            );
        }

        $hasFactory = $factoryMethod !== null || $factoryClosure !== null;

        foreach ($properties as $name => $property) {
            if (! isset($mappedProperties[$name])) {
                if ($hasFactory || ($property['optional'] ?? false)) {
                    continue;
                }

                throw new DomainDefinitionException(
                    $property['span'],
                    "Property \${$name} on {$class} is not covered by the explicit value-object mapping.",
                );
            }
        }

        if (! $hasFactory) {
            foreach ($constructorParams as $name => $param) {
                if (! isset($mappedProperties[$name]) || ! isset($seenProperties[$name])) {
                    if ($param['hasDefault']) {
                        continue;
                    }

                    throw new DomainDefinitionException(
                        $param['span'],
                        "Constructor parameter \${$name} on {$class} is not covered by the explicit value-object mapping.",
                    );
                }

                $field = null;

                foreach ($fields as $candidate) {
                    if ($candidate->property === $name) {
                        $field = $candidate;

                        break;
                    }
                }

                if ($field !== null) {
                    $this->assertTypeMatches(
                        $field->type,
                        $param['type'],
                        $param['span'],
                        $field->name,
                        $class,
                        $field->type->kind === MappedTypeKind::Integer && $field->accessor !== null,
                    );
                }
            }
        }

        $this->assertConstruction($reflection, $class, $fields, $factoryMethod, $factoryClosure, $located->span);

        return ValueObjectMapping::fromValidated(
            class: $class,
            shortName: $reflection->getShortName(),
            file: $located->file,
            span: $located->span,
            fields: $fields,
            factoryMethod: $factoryMethod,
            factoryClosure: $factoryClosure,
        );
    }

    private function traitStateContributor(string $traitName): ?string
    {
        $seen = [];
        $pending = [$traitName];

        while ($pending !== []) {
            $current = array_shift($pending);
            $normalized = ltrim($current, '\\');

            if (isset($seen[$normalized])) {
                continue;
            }

            $seen[$normalized] = true;

            if (! trait_exists($normalized)) {
                continue;
            }

            $reflection = new ReflectionClass($normalized);

            if ($reflection->getProperties() !== []) {
                return $reflection->getName();
            }

            foreach ($reflection->getTraitNames() as $nested) {
                $pending[] = $nested;
            }
        }

        return null;
    }

    private function propertyMutatedOutsideConstructor(Class_ $classNode, string $property): bool
    {
        $finder = new NodeFinder();

        foreach ($classNode->stmts as $statement) {
            if (! $statement instanceof ClassMethod
                || strtolower($statement->name->toString()) === '__construct'
                || $statement->stmts === null) {
                continue;
            }

            $mutations = $finder->find(
                $statement->stmts,
                function (Node $node) use ($property): bool {
                    if ($node instanceof Expr\Assign
                        || $node instanceof Expr\AssignOp
                        || $node instanceof Expr\AssignRef
                        || $node instanceof Expr\PreInc
                        || $node instanceof Expr\PostInc
                        || $node instanceof Expr\PreDec
                        || $node instanceof Expr\PostDec) {
                        return $node->var instanceof Expr\PropertyFetch
                            && $this->isThisProperty($node->var, $property);
                    }

                    if ($node instanceof \PhpParser\Node\Stmt\Unset_) {
                        foreach ($node->vars as $var) {
                            if ($var instanceof Expr\PropertyFetch && $this->isThisProperty($var, $property)) {
                                return true;
                            }
                        }
                    }

                    return false;
                },
            );

            if ($mutations !== []) {
                return true;
            }
        }

        return false;
    }

    private function isThisProperty(Expr\PropertyFetch $fetch, string $property): bool
    {
        return $fetch->var instanceof Expr\Variable
            && $fetch->var->name === 'this'
            && $fetch->name instanceof Identifier
            && $fetch->name->toString() === $property;
    }

    /**
     * @param  ReflectionClass<object>  $reflection
     */
    private function assertAccessorMatches(ReflectionClass $reflection, FieldMapping $mapping, string $class, bool $allowCanonicalString = false): void
    {
        $accessor = (string) $mapping->accessor;

        if (! $reflection->hasMethod($accessor)) {
            throw new DomainDefinitionException(
                $mapping->span,
                "Mapped field {$mapping->name} on {$class} refers to unknown accessor method {$accessor}().",
            );
        }

        $method = $reflection->getMethod($accessor);

        if (! $method->isPublic() || $method->isStatic()) {
            throw new DomainDefinitionException(
                $mapping->span,
                "Accessor method {$accessor}() for mapped field {$mapping->name} on {$class} must be a public instance method.",
            );
        }

        if ($method->getNumberOfRequiredParameters() > 0 || $method->isVariadic()) {
            throw new DomainDefinitionException(
                $mapping->span,
                "Accessor method {$accessor}() for mapped field {$mapping->name} on {$class} must take no required parameters.",
            );
        }

        if (! $this->reflectionTypeMatches($mapping->type, $method->getReturnType(), $class, $allowCanonicalString)) {
            throw new DomainDefinitionException(
                $mapping->span,
                "Accessor method {$accessor}() for mapped field {$mapping->name} on {$class} must declare return type {$mapping->type->describe()}.",
            );
        }
    }

    /**
     * @param  ReflectionClass<object>  $reflection
     * @param  list<ValueObjectField>  $fields
     */
    private function assertConstruction(
        ReflectionClass $reflection,
        string $class,
        array $fields,
        ?string $factoryMethod,
        ?Closure $factoryClosure,
        SourceSpan $span,
    ): void {
        if ($factoryMethod !== null && $factoryClosure !== null) {
            throw new DomainDefinitionException($span, "Value object {$class} declares both a method and closure factory; choose one.");
        }

        if ($factoryMethod !== null) {
            if (! $reflection->hasMethod($factoryMethod)) {
                throw new DomainDefinitionException($span, "Value object {$class} refers to unknown factory method {$factoryMethod}().");
            }

            $method = new ReflectionMethod($class, $factoryMethod);

            if (! $method->isPublic() || ! $method->isStatic()) {
                throw new DomainDefinitionException($span, "Factory method {$class}::{$factoryMethod}() must be public and static.");
            }

            $this->assertFactoryParameters($method->getParameters(), $fields, $class, "Factory method {$class}::{$factoryMethod}()", $span);

            return;
        }

        if ($factoryClosure !== null) {
            $function = new ReflectionFunction($factoryClosure);
            $this->assertFactoryParameters($function->getParameters(), $fields, $class, "Closure factory for {$class}", $span);

            return;
        }

        if ($fields === []) {
            return;
        }

        $constructor = $reflection->getConstructor();

        if ($constructor === null) {
            return;
        }

        if (! $constructor->isPublic()) {
            throw new DomainDefinitionException(
                $span,
                "Value object {$class} has a non-public constructor; declare a factory method or closure factory in the mapping.",
            );
        }
    }

    /**
     * @param  list<\ReflectionParameter>  $parameters
     * @param  list<ValueObjectField>  $fields
     */
    private function assertFactoryParameters(array $parameters, array $fields, string $class, string $label, SourceSpan $span): void
    {
        if (count($parameters) !== count($fields)) {
            throw new DomainDefinitionException(
                $span,
                "{$label} for {$class} must accept exactly " . count($fields) . ' mapped field value(s) in mapping order; got ' . count($parameters) . '.',
            );
        }

        foreach ($parameters as $index => $parameter) {
            if ($parameter->isVariadic() || $parameter->isPassedByReference()) {
                throw new DomainDefinitionException(
                    $span,
                    "{$label} for {$class} parameter \${$parameter->getName()} must not be variadic or passed by reference.",
                );
            }

            $field = $fields[$index];

            $allowCanonicalString = $field->type->kind === MappedTypeKind::Integer && $field->accessor !== null;

            if (! $this->reflectionTypeMatches($field->type, $parameter->getType(), $class, $allowCanonicalString)) {
                throw new DomainDefinitionException(
                    $field->mappingSpan,
                    "{$label} for {$class} parameter \${$parameter->getName()} must have type {$field->type->describe()} for mapped field {$field->name}.",
                );
            }
        }
    }

    private function reflectionTypeMatches(
        MappedType $mapped,
        ?ReflectionType $type,
        string $selfClass,
        bool $allowCanonicalString = false,
    ): bool {
        if (! $type instanceof ReflectionNamedType || $type->allowsNull()) {
            return false;
        }

        $name = $type->getName();

        if ($mapped->kind === MappedTypeKind::Integer) {
            return $name === 'int' || ($allowCanonicalString && $name === 'string');
        }

        if ($mapped->kind === MappedTypeKind::Boolean) {
            return $name === 'bool';
        }

        $expected = (string) $mapped->className;

        if ($name === 'self' || $name === 'static') {
            return $mapped->kind === MappedTypeKind::ValueObject && strcasecmp($selfClass, $expected) === 0;
        }

        return strcasecmp(ltrim($name, '\\'), $expected) === 0;
    }

    /**
     * @return array{kind: string, className: ?string, label: string, span: SourceSpan}
     */
    private function declaredType(LocatedClass $located, Node $typeNode, string $selfClass): array
    {
        $span = $this->locator->nodeSpan($located, $typeNode);

        if ($typeNode instanceof Identifier) {
            $name = strtolower($typeNode->toString());

            return match ($name) {
                'int' => ['kind' => 'int', 'className' => null, 'label' => 'int', 'span' => $span],
                'bool' => ['kind' => 'bool', 'className' => null, 'label' => 'bool', 'span' => $span],
                'string' => ['kind' => 'string', 'className' => null, 'label' => 'string', 'span' => $span],
                'self', 'static' => ['kind' => 'class', 'className' => $selfClass, 'label' => 'self', 'span' => $span],
                default => ['kind' => 'other', 'className' => null, 'label' => $typeNode->toString(), 'span' => $span],
            };
        }

        if ($typeNode instanceof Name) {
            $raw = $typeNode->toString();

            if (in_array(strtolower($raw), ['self', 'static'], true)) {
                return ['kind' => 'class', 'className' => $selfClass, 'label' => $raw, 'span' => $span];
            }

            $resolved = ltrim($raw, '\\');

            if (enum_exists($resolved)) {
                return ['kind' => 'enum', 'className' => FiniteEnum::fromClass($resolved)->class, 'label' => $resolved, 'span' => $span];
            }

            if (class_exists($resolved)) {
                return ['kind' => 'class', 'className' => (new ReflectionClass($resolved))->getName(), 'label' => $resolved, 'span' => $span];
            }

            return ['kind' => 'other', 'className' => null, 'label' => $raw, 'span' => $span];
        }

        return ['kind' => 'other', 'className' => null, 'label' => 'unsupported type', 'span' => $span];
    }

    /**
     * @param  array{kind: string, className: ?string, label: string, span: SourceSpan}  $declared
     */
    private function assertTypeMatches(
        MappedType $mapped,
        array $declared,
        SourceSpan $span,
        string $fieldName,
        string $class,
        bool $allowCanonicalString = false,
    ): void {
        $matches = match ($mapped->kind) {
            MappedTypeKind::Integer => $declared['kind'] === 'int'
                || ($allowCanonicalString && $declared['kind'] === 'string'),
            MappedTypeKind::Boolean => $declared['kind'] === 'bool',
            MappedTypeKind::Enum => $declared['kind'] === 'enum'
                && $declared['className'] !== null
                && $mapped->className !== null
                && strcasecmp($declared['className'], $mapped->className) === 0,
            MappedTypeKind::ValueObject => $declared['kind'] === 'class'
                && $declared['className'] !== null
                && $mapped->className !== null
                && strcasecmp($declared['className'], $mapped->className) === 0,
        };

        if (! $matches) {
            throw new DomainDefinitionException(
                $span,
                "Type mismatch for mapped field {$fieldName} on {$class}: mapping expects {$mapped->describe()}, but PHP declares {$declared['label']}; implicit conversions outside the explicit mapping are rejected.",
            );
        }
    }
}
