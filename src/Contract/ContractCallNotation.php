<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;

/**
 * Shared validation of contract call notation. Attributes are parsed by the
 * symbolic parser, while domain contracts are resolved from PHP attribute AST
 * nodes; both use this helper so diagnostics and accepted syntax agree.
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
    ): ?string {
        $calledName = self::calledName($call);

        if ($kind === ContractClauseKind::Requires) {
            if ($calledName !== null) {
                return sprintf(
                    'Contract Requires for %s cannot call %s(): there is no result yet. Only Ensures may call %s() to denote the returned value.',
                    $methodName,
                    $calledName,
                    $methodName,
                );
            }

            return sprintf(
                'Contract Requires for %s cannot call a dynamic callable: there is no result yet. Only Ensures may call %s() to denote the returned value.',
                $methodName,
                $methodName,
            );
        }

        if ($calledName === null) {
            return sprintf(
                'Contract Ensures for %s cannot call a dynamic callable; only %s() with its own parameters in order denotes the returned value.',
                $methodName,
                $methodName,
            );
        }

        if (! self::isOwnBareCall($call, $methodName)) {
            return sprintf(
                'Contract Ensures for %s cannot call %s(): the contract calls %s, the method is %s. Only %s() may be called; %s() with its own parameters in order denotes the returned value, and %s() with other arguments invokes the method again for sampled checks.',
                $methodName,
                $calledName,
                $calledName,
                $methodName,
                $methodName,
                $methodName,
                $methodName,
            );
        }

        return null;
    }

    /**
     * Whether the call is the canonical result notation: the contract method
     * itself called with its own parameters in their declared order.
     *
     * @param  list<string>  $parameterNames
     */
    public static function isCanonicalResultCall(Expr\CallLike $call, string $methodName, array $parameterNames): bool
    {
        return self::isOwnBareCall($call, $methodName)
            && self::hasOwnParametersInOrder($call, $parameterNames);
    }

    private static function isOwnBareCall(Expr\CallLike $call, string $methodName): bool
    {
        if (! $call instanceof Expr\FuncCall || ! $call->name instanceof Name) {
            return false;
        }

        return strcasecmp($call->name->toString(), $methodName) === 0;
    }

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

    private static function calledName(Expr\CallLike $call): ?string
    {
        if ($call instanceof Expr\FuncCall) {
            return $call->name instanceof Name ? $call->name->toString() : null;
        }

        if ($call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall) {
            return $call->name instanceof \PhpParser\Node\Identifier
                ? $call->name->toString()
                : null;
        }

        if ($call instanceof Expr\StaticCall) {
            if (! $call->name instanceof \PhpParser\Node\Identifier) {
                return null;
            }

            return $call->class instanceof Name
                ? $call->class->toString() . '::' . $call->name->toString()
                : $call->name->toString();
        }

        if ($call instanceof Expr\New_ && $call->class instanceof Name) {
            return 'new ' . $call->class->toString();
        }

        return null;
    }
}
