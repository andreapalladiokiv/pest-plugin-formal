<?php

declare(strict_types=1);

namespace Pest\Formal\Integration\PHPStan;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;
use Pest\Formal\Domain\Contract\DomainContractResolver;
use Pest\Formal\Domain\DomainDefinitionException;
use Pest\Formal\Domain\ValueObjectMappingProvider;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PhpParser\Node;

/**
 * Optional PHPStan rule. It validates Requires/Ensures contract attributes
 * through the same DomainContractResolver used by the Pest adapter and reports
 * the same source-located diagnostics. It is not auto-registered; consumers
 * opt in with a phpstan.neon service entry and mapping provider classes.
 *
 * @implements Rule<InClassNode>
  * @api
  */
final class DomainContractRule implements Rule
{
    /**
     * @param  list<class-string<ValueObjectMappingProvider>>  $mappingProviders
     */
    public function __construct(
        private readonly array $mappingProviders = [],
    ) {}

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node instanceof InClassNode) {
            return [];
        }

        $classReflection = $node->getClassReflection();
        $className = $classReflection->getName();
        $registry = new ValueObjectMappingRegistry();

        try {
            foreach ($this->mappingProviders as $providerClass) {
                if (! class_exists($providerClass)) {
                    throw new \RuntimeException("Value-object mapping provider not found: {$providerClass}");
                }

                $provider = new $providerClass();

                if (! $provider instanceof ValueObjectMappingProvider) {
                    throw new \RuntimeException("Value-object mapping provider {$providerClass} must implement ".ValueObjectMappingProvider::class.'.');
                }

                $provider->register($registry);
            }

            $registry->validate();
        } catch (DomainDefinitionException $exception) {
            return [
                RuleErrorBuilder::message($exception->reason)
                    ->identifier('pestFormal.mapping')
                    ->file($exception->span->file)
                    ->line($exception->span->startLine)
                    ->build(),
            ];
        } catch (\RuntimeException $exception) {
            return [
                RuleErrorBuilder::message($exception->getMessage())
                    ->identifier('pestFormal.mapping_provider')
                    ->build(),
            ];
        }

        $resolver = new DomainContractResolver($registry);
        $reflection = $classReflection->getNativeReflection();
        $errors = [];

        foreach ($reflection->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() !== $className) {
                continue;
            }

            $hasContract = false;

            foreach ($method->getAttributes() as $attribute) {
                $attributeName = ltrim($attribute->getName(), '\\');

                if (strcasecmp($attributeName, Requires::class) === 0
                    || strcasecmp($attributeName, Ensures::class) === 0) {
                    $hasContract = true;

                    break;
                }
            }

            if (! $hasContract) {
                continue;
            }

            $report = $resolver->validateMethod($className, $method->getName());

            foreach ($report->diagnostics as $diagnostic) {
                $errors[] = RuleErrorBuilder::message($diagnostic->describe())
                    ->identifier('pestFormal.'.str_replace('_', '.', $diagnostic->code))
                    ->file($diagnostic->span->file)
                    ->line($diagnostic->span->startLine)
                    ->build();
            }
        }

        return $errors;
    }
}
