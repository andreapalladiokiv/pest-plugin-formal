<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Domain\LocatedClass;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\SourceSpan;
use Pest\Formal\Expression\VariableEnvironment;
use PhpParser\Node\Attribute;
use PhpParser\Node\Scalar;

/**
 * Discovers and parses #[Invariant] attributes of a class, its parent classes
 * and used traits into shared class-invariant representations. Conditions use
 * the same PHP expression model as method contracts and carry exact source
 * spans in the declaring file.
 *
 * @api
 */
final class ClassInvariantDiscovery
{
    private readonly ContractExpressionParser $expressions;

    private readonly InvariantSourceCollector $collector;

    /** @var array<string, list<ClassInvariant>> */
    private array $cache = [];

    private readonly ?ValueObjectMappingRegistry $mappings;

    public function __construct(
        ?ValueObjectMappingRegistry $mappings = null,
        ?ContractExpressionParser $expressions = null,
        ?InvariantSourceCollector $collector = null,
    ) {
        $this->mappings = $mappings;
        $this->expressions = $expressions ?? new ContractExpressionParser();
        $this->collector = $collector ?? new InvariantSourceCollector();
    }

    /**
     * @return list<ClassInvariant>
     */
    public function discover(string $class): array
    {
        $normalized = ltrim(trim($class), '\\');
        $key = strtolower($normalized);

        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $declarations = $this->collector->collect($normalized);
        $invariants = [];

        foreach ($declarations as $declaration) {
            $attribute = $declaration['attribute'];
            $located = $declaration['located'];
            $receiver = $declaration['receiver'];
            [$rawExpression, $contentStartOffset, $attributeSpan] = $this->attributeString($attribute, $located);
            $context = new ContractExpressionContext(
                kind: ContractClauseKind::Invariant,
                methodName: '__invariant',
                parameters: [],
                resultType: null,
                isStatic: false,
                resultEnumClass: null,
                resultValueObjectClass: null,
                mappings: $this->mappings ?? new ValueObjectMappingRegistry(),
                classNameResolver: $this->classNameResolver($located, $receiver),
                contractClass: $receiver,
                contractIsEnum: false,
                constantClass: $declaration['constantClass'],
            );
            $expression = $this->expressions->parseString(
                $rawExpression,
                new VariableEnvironment([]),
                $located->file,
                $located->source,
                $contentStartOffset,
                $context,
            );

            if ($expression->type() !== ExpressionType::Boolean) {
                throw new ParseException(
                    $expression->span() ?? $attributeSpan,
                    'Invariant clause must evaluate to a Boolean expression.',
                );
            }

            $invariants[] = new ClassInvariant(
                declaringClass: $declaration['owner'],
                expression: $expression,
                span: $expression->span() ?? $attributeSpan,
                source: ContractSource::Attribute,
            );
        }

        return $this->cache[$key] = $invariants;
    }

    /**
     * @return \Closure(string): string
     */
    private function classNameResolver(LocatedClass $located, string $receiver): \Closure
    {
        $imports = $located->imports;
        $namespacedName = $located->classNode->namespacedName?->toString() ?? $located->class;
        $position = strrpos($namespacedName, '\\');
        $namespace = $position === false ? '' : substr($namespacedName, 0, $position);

        return static function (string $raw) use ($imports, $namespace, $receiver): string {
            $raw = trim($raw);

            if (str_starts_with($raw, '\\')) {
                return ltrim($raw, '\\');
            }

            if (strcasecmp($raw, 'self') === 0 || strcasecmp($raw, 'static') === 0) {
                return $receiver;
            }

            $parts = explode('\\', $raw, 2);
            $first = strtolower($parts[0]);
            $rest = $parts[1] ?? null;

            if (isset($imports[$first])) {
                return $imports[$first] . ($rest !== null ? '\\' . $rest : '');
            }

            return $namespace === '' ? $raw : $namespace . '\\' . $raw;
        };
    }

    /**
     * @return array{string, int, SourceSpan}
     */
    private function attributeString(Attribute $attribute, LocatedClass $located): array
    {
        $attributeSpan = $this->nodeSpan($located, $attribute);

        if (count($attribute->args) !== 1) {
            throw new ParseException($attributeSpan, 'Invariant attribute requires exactly one condition string argument.');
        }

        $argument = $attribute->args[0];

        if ($argument->name !== null && $argument->name->toString() !== 'condition') {
            throw new ParseException($attributeSpan, 'Invariant attribute argument must be named "condition" or positional.');
        }

        if ($argument->byRef || $argument->unpack || ! $argument->value instanceof Scalar\String_) {
            throw new ParseException($attributeSpan, 'Invariant attribute condition must be a plain string literal.');
        }

        $stringNode = $argument->value;
        $valueSpan = $this->nodeSpan($located, $stringNode);
        $start = $stringNode->getStartFilePos();
        $end = $stringNode->getEndFilePos();
        $raw = substr($located->source, $start, $end - $start + 1);
        $quote = $raw[0] ?? '';
        $rawContent = strlen($raw) >= 2 ? substr($raw, 1, -1) : '';

        if (($quote !== "'" && $quote !== '"') || ($raw[strlen($raw) - 1] ?? '') !== $quote || $rawContent !== $stringNode->value) {
            throw new ParseException($valueSpan, 'Invariant attribute expression must be a plain string literal without escapes or interpolation.');
        }

        return [$rawContent, $start + 1, $valueSpan];
    }

    private function nodeSpan(LocatedClass $located, \PhpParser\Node $node): SourceSpan
    {
        return SourceSpan::fromOffsets(
            $located->file,
            $located->source,
            $node->getStartFilePos(),
            $node->getEndFilePos(),
        );
    }
}
