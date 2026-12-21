<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

use Closure;
use InvalidArgumentException;

/**
 * Explicit connection between a PHP stateful specification and a Lean model.
 * It names the Lean state/command/outcome types, initial expression and
 * transition expression used to generate proof obligations.
  * @api
  */
final readonly class StatefulLeanModel
{
    /**
     * @param  list<StatefulLeanBinder>  $initialBinders
     * @param  list<string>  $imports
     * @param  list<string>  $opens
     * @param  list<string>  $sourceFiles  Relative paths under the package lean/ directory.
     * @param  (Closure(InitialState): string)|null  $initialStateExpression  Explicit mapper
     *         from each declared PHP initial state to its Lean state expression. Required when a
     *         specification declares multiple initial states.
     */
    public function __construct(
        public string $namespace,
        public string $stateType,
        public string $initialExpression,
        public string $commandType,
        public string $outcomeType,
        public string $transitionExpression,
        public array $initialBinders = [],
        public array $imports = [],
        public array $opens = [],
        public array $sourceFiles = [],
        public ?Closure $initialStateExpression = null,
    ) {
        foreach (['namespace' => $namespace, 'stateType' => $stateType, 'commandType' => $commandType, 'outcomeType' => $outcomeType] as $label => $value) {
            if (trim($value) === '') {
                throw new InvalidArgumentException("Stateful Lean model {$label} must not be empty.");
            }
        }

        if (trim($initialExpression) === '' || trim($transitionExpression) === '') {
            throw new InvalidArgumentException('Stateful Lean model requires initial and transition expressions.');
        }

        foreach ($sourceFiles as $file) {
            if ($file === '' || str_starts_with($file, '/') || preg_match('#(^|/)\.\.(/|$)#', $file) === 1) {
                throw new InvalidArgumentException("Invalid Lean model source file path: {$file}");
            }
        }
    }
}
