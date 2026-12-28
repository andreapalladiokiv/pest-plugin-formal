<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;

/**
 * Shared validation of contract call notation. Attributes are parsed by the
 * symbolic parser, while domain contracts are resolved from PHP attribute AST
 * nodes; both use this helper so diagnostics and accepted syntax agree.
 *
 * Conditions use ordinary PHP expressions. A contract method is called as
 * `$this->method(...)` for an instance method or `self::method(...)` for a
 * static method. Bare function calls and calls on other receivers or names are
 * refused.
 *
 * @internal
 */
final class ContractCallNotation
{
    /**
     * @param  list<string>  $parameterNames
     */
    public static function diagnose(
        Expr\CallLike $call,
        ContractClauseKind $kind,
        string $methodName,
        array $parameterNames,
        bool $methodIsStatic = false,
        ?string $receiverVariableName = null,
        bool $thisSyntaxAllowed = true,
    ): ?string {
        if (! $thisSyntaxAllowed
            && $call instanceof Expr\MethodCall
            && $call->var instanceof Expr\Variable
            && $call->var->name === 'this') {
            return '$this in a contract() closure would be the test object in PHP, not the method receiver; declare a receiver parameter with ->receiver(\'subject\') and use that name in the closure, or use an attribute for $this.';
        }


        if ($kind === ContractClauseKind::Invariant) {
            return sprintf(
                'Contract Invariant cannot call %s: method calls are not allowed in invariant conditions; an invariant may read $this->field and class constants only.',
                self::callDescription($call),
            );
        }

        if (strcasecmp($methodName, '__construct') === 0) {
            return sprintf(
                'Contract %s for constructor %s cannot call %s: a constructor has no result value and cannot be called in a condition.',
                ucfirst($kind->value),
                $methodName,
                self::callDescription($call),
            );
        }

        if ($kind === ContractClauseKind::Requires) {
            $description = self::callDescription($call);

            return sprintf(
                'Contract Requires for %s cannot call %s: there is no result yet. Calls are not allowed in Requires; only Ensures may call %s to denote the returned value.',
                $methodName,
                $description,
                self::notation($methodName, $methodIsStatic),
            );
        }

        if ($call instanceof Expr\FuncCall) {
            if (! $call->name instanceof Name) {
                return self::dynamicCallProblem($methodName, $methodIsStatic);
            }

            $calledName = $call->name->toString();
            $suggestion = self::notation($methodName, $methodIsStatic);

            if (strcasecmp($calledName, $methodName) === 0) {
                return sprintf(
                    'Contract Ensures for %s cannot use bare call %s(): bare calls are always refused because the contract language has no functions of its own. Write %s instead; %s with its own parameters in order denotes the returned value without calling the method again.',
                    $methodName,
                    $calledName,
                    $suggestion,
                    $suggestion,
                );
            }

            return sprintf(
                'Contract Ensures for %s cannot call %s(): bare calls are always refused, and the contract calls %s, the method is %s. Only %s may be called; %s with its own parameters in order denotes the returned value, and %s with other arguments invokes the method again for sampled checks.',
                $methodName,
                $calledName,
                $calledName,
                $methodName,
                $suggestion,
                $suggestion,
                $suggestion,
            );
        }

        if ($call instanceof Expr\MethodCall) {
            if (! $call->name instanceof Identifier) {
                return self::dynamicCallProblem($methodName, $methodIsStatic);
            }

            $calledName = $call->name->toString();

            $receiverMatches = $call->var instanceof Expr\Variable
                && is_string($call->var->name)
                && ($call->var->name === 'this' || ($receiverVariableName !== null && $call->var->name === $receiverVariableName));

            if (! $receiverMatches) {
                $receiver = $call->var instanceof Expr\Variable && is_string($call->var->name)
                    ? '$' . $call->var->name
                    : 'that expression';

                return sprintf(
                    'Contract Ensures for %s cannot call %s->%s(): %sOnly %s may be called; calls are allowed only on $this for an instance method or self for a static method.',
                    $methodName,
                    $receiver,
                    $calledName,
                    self::renamedPrefix($calledName, $methodName),
                    self::notation($methodName, $methodIsStatic),
                );
            }

            if ($methodIsStatic) {
                return sprintf(
                    'Contract Ensures for %s cannot call $this->%s(): %s%s is a static method, so it must be called as %s, not on $this.',
                    $methodName,
                    $calledName,
                    self::renamedPrefix($calledName, $methodName),
                    $methodName,
                    self::notation($methodName, true),
                );
            }

            if (strcasecmp($calledName, $methodName) !== 0) {
                return self::wrongNameProblem($calledName, $methodName, false);
            }

            return null;
        }

        if ($call instanceof Expr\StaticCall) {
            if (! $call->class instanceof Name || ! $call->name instanceof Identifier) {
                return self::dynamicCallProblem($methodName, $methodIsStatic);
            }

            $calledName = $call->name->toString();
            $receiver = $call->class->toString();
            $suggestion = self::notation($methodName, $methodIsStatic);

            if (strcasecmp($receiver, 'self') !== 0) {
                return sprintf(
                    'Contract Ensures for %s cannot call %s::%s(): %sOnly %s may be called; calls are allowed only on $this for an instance method or self for a static method.',
                    $methodName,
                    $receiver,
                    $calledName,
                    self::renamedPrefix($calledName, $methodName),
                    $suggestion,
                );
            }

            if (! $methodIsStatic) {
                return sprintf(
                    'Contract Ensures for %s cannot call self::%s(): %s%s is an instance method, so it must be called as %s, not with self::.',
                    $methodName,
                    $calledName,
                    self::renamedPrefix($calledName, $methodName),
                    $methodName,
                    $suggestion,
                );
            }

            if (strcasecmp($calledName, $methodName) !== 0) {
                return self::wrongNameProblem($calledName, $methodName, true);
            }

            return null;
        }

        return sprintf(
            'Contract Ensures for %s cannot call %s; only %s may be called, as %s. Constructors, nullsafe calls, dynamic callables and other calls are not supported.',
            $methodName,
            self::callDescription($call),
            $methodName,
            self::notation($methodName, $methodIsStatic),
        );
    }

    /**
     * Whether the call is the canonical result notation: the contract method
     * itself called on the matching receiver with its own parameters in their
     * declared order.
     *
     * @param  list<string>  $parameterNames
     */
    public static function isCanonicalResultCall(
        Expr\CallLike $call,
        string $methodName,
        array $parameterNames,
        bool $methodIsStatic = false,
        ?string $receiverVariableName = null,
    ): bool {
        return self::isOwnMethodCall($call, $methodName, $methodIsStatic, $receiverVariableName)
            && self::hasOwnParametersInOrder($call, $parameterNames);
    }

    private static function isOwnMethodCall(
        Expr\CallLike $call,
        string $methodName,
        bool $methodIsStatic,
        ?string $receiverVariableName = null,
    ): bool {
        if ($methodIsStatic) {
            return $call instanceof Expr\StaticCall
                && $call->class instanceof Name
                && strcasecmp($call->class->toString(), 'self') === 0
                && $call->name instanceof Identifier
                && strcasecmp($call->name->toString(), $methodName) === 0;
        }

        return $call instanceof Expr\MethodCall
            && $call->var instanceof Expr\Variable
            && is_string($call->var->name)
            && ($call->var->name === 'this' || ($receiverVariableName !== null && $call->var->name === $receiverVariableName))
            && $call->name instanceof Identifier
            && strcasecmp($call->name->toString(), $methodName) === 0;
    }

    /**
     * @param  list<string>  $parameterNames
     */
    /**
     * @param  list<string>  $parameterNames
     */
    private static function hasOwnParametersInOrder(Expr\CallLike $call, array $parameterNames): bool
    {
        $rawArgs = $call->getRawArgs();

        if (count($rawArgs) !== count($parameterNames)) {
            return false;
        }

        foreach ($rawArgs as $index => $argument) {
            if (! $argument instanceof Arg
                || $argument->name !== null
                || $argument->byRef
                || $argument->unpack
                || ! $argument->value instanceof Expr\Variable
                || ! is_string($argument->value->name)
                || $argument->value->name !== $parameterNames[$index]) {
                return false;
            }
        }

        return true;
    }

    private static function wrongNameProblem(string $calledName, string $methodName, bool $methodIsStatic): string
    {
        $suggestion = self::notation($methodName, $methodIsStatic);

        return sprintf(
            'Contract Ensures for %s cannot call %s: the contract calls %s, the method is %s. Only %s may be called; %s with its own parameters in order denotes the returned value, and %s with other arguments invokes the method again for sampled checks.',
            $methodName,
            $calledName,
            $calledName,
            $methodName,
            $suggestion,
            $suggestion,
            $suggestion,
        );
    }

    private static function renamedPrefix(string $calledName, string $methodName): string
    {
        if (strcasecmp($calledName, $methodName) === 0) {
            return '';
        }

        return sprintf('the contract calls %s, the method is %s. ', $calledName, $methodName);
    }

    private static function dynamicCallProblem(string $methodName, bool $methodIsStatic): string
    {
        $suggestion = self::notation($methodName, $methodIsStatic);

        return sprintf(
            'Contract Ensures for %s cannot make a dynamic call; only %s may be called, as %s.',
            $methodName,
            $methodName,
            $suggestion,
        );
    }

    private static function notation(string $methodName, bool $methodIsStatic): string
    {
        return $methodIsStatic
            ? "self::{$methodName}(...)"
            : "\$this->{$methodName}(...)";
    }

    private static function callDescription(Expr\CallLike $call): string
    {
        if ($call instanceof Expr\FuncCall) {
            return $call->name instanceof Name ? $call->name->toString() . '()' : 'a dynamic callable';
        }

        if ($call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall) {
            if (! $call->name instanceof Identifier) {
                return 'a dynamic method call';
            }

            $receiver = $call->var instanceof Expr\Variable && is_string($call->var->name)
                ? '$' . $call->var->name
                : 'this expression';

            return $receiver . '->' . $call->name->toString() . '()';
        }

        if ($call instanceof Expr\StaticCall) {
            if (! $call->name instanceof Identifier) {
                return 'a dynamic static call';
            }

            $class = $call->class instanceof Name ? $call->class->toString() : 'dynamic class';

            return $class . '::' . $call->name->toString() . '()';
        }

        if ($call instanceof Expr\New_ && $call->class instanceof Name) {
            return 'new ' . $call->class->toString() . '()';
        }

        return 'this call';
    }
}
