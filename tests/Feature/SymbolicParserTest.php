<?php

declare(strict_types=1);

/*
 * @php-cs-fixer-ignore no_multiple_statements_per_line
 *
 * The ambiguous closure location test intentionally declares two arrow
 * functions on one line to exercise the parser diagnostic.
 */

use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Dsl\SymbolicExpressionParser;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Expression\VariableEnvironment;
use Pest\Formal\Expression\VariableReference;
use Pest\Formal\Tests\Support\Tools;

function refundBindings(): array
{
    return [
        new VariableBinding('captured', ExpressionType::Integer),
        new VariableBinding('refunded', ExpressionType::Integer),
        new VariableBinding('amount', ExpressionType::Integer),
    ];
}

/**
 * @return list<string>
 */
function referencedVariables(Expression $expression): array
{
    if ($expression instanceof VariableReference) {
        return [$expression->name];
    }

    if ($expression instanceof BinaryExpression) {
        return [
            ...referencedVariables($expression->left),
            ...referencedVariables($expression->right),
        ];
    }

    return [];
}

it('maps named variables consistently across both refund closures without executing them', function (): void {
    $parser = new PropertyParser();

    $property = $parser->parse(
        'an accepted refund preserves the captured amount limit',
        refundBindings(),
        function ($captured, $refunded, $amount) {
            return 0 <= $refunded && $refunded <= $captured
                && 0 < $amount && $amount <= $captured - $refunded;
        },
        function ($amount, $captured, $refunded) {
            return $refunded + $amount <= $captured;
        },
    );

    expect($property->name)->toBe('an accepted refund preserves the captured amount limit');
    expect(referencedVariables($property->assumption))->toContain('captured', 'refunded', 'amount');
    expect(referencedVariables($property->conclusion))->toContain('captured', 'refunded', 'amount');
    expect($property->assumption->span()?->file)->toBe(__FILE__);
    expect($property->conclusion->span()?->file)->toBe(__FILE__);
    expect($property->conclusion->span()?->startLine)->toBeGreaterThan(0);
});

it('preserves source spans and handles several properties in one file', function (): void {
    $parser = new PropertyParser();
    $bindings = [new VariableBinding('x', ExpressionType::Integer)];

    $first = $parser->parse(
        'first property',
        $bindings,
        fn($x) => 0 < $x,
        fn($x) => 0 <= $x,
    );
    $second = $parser->parse(
        'second property',
        $bindings,
        fn($x) => $x <= 10,
        fn($x) => $x - 1 < $x,
    );

    expect($first->assumption->span()?->startLine)->not->toBe($second->assumption->span()?->startLine);
    expect($first->conclusion->span()?->startLine)->not->toBe($second->conclusion->span()?->startLine);
    expect($first->assumption->span()?->format())->toContain(__FILE__ . ':');
    expect($second->assumption->span()?->format())->toContain(__FILE__ . ':');
    expect($first->name)->not->toBe($second->name);
});

it('rejects calls without executing the closure expression', function (): void {
    $sideEffect = false;
    $trigger = function () use (&$sideEffect): bool {
        $sideEffect = true;

        return true;
    };
    $closure = fn($x) => $trigger();

    $environment = new VariableEnvironment([new VariableBinding('x', ExpressionType::Integer)]);

    try {
        (new SymbolicExpressionParser())->parse($closure, $environment);
        $this->fail('Expected a parse exception.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())->toContain('calls are not supported');
        expect($exception->getMessage())->toContain(__FILE__ . ':');
        expect($exception->span)->not->toBeNull();
        expect($exception->span?->format())->toContain(__FILE__ . ':');
    }

    expect($sideEffect)->toBeFalse();
});

it('rejects mutations', function (): void {
    $environment = new VariableEnvironment([new VariableBinding('x', ExpressionType::Integer)]);
    $closure = fn($x) => $x++ > 0;

    expect(fn() => (new SymbolicExpressionParser())->parse($closure, $environment))
        ->toThrow(ParseException::class, 'Mutations and assignments are not supported');
});

it('rejects implicit coercions and type errors', function (string $kind, string $message): void {
    $environment = new VariableEnvironment([
        new VariableBinding('x', ExpressionType::Integer),
        new VariableBinding('flag', ExpressionType::Boolean),
    ]);

    $closure = match ($kind) {
        'loose-comparison' => fn($x) => $x == 1,
        'cast' => fn($x) => (int) $x === 1,
        'concat' => fn($x) => $x . '1',
        'string' => fn($x) => '1',
        'float' => fn($x) => 1.5 < $x,
        'type' => fn($x, $flag) => $x + $flag,
        'unknown' => fn($x) => $x + $unknown,
        default => throw new LogicException('unknown case'),
    };

    expect(fn() => (new SymbolicExpressionParser())->parse($closure, $environment))
        ->toThrow(ParseException::class, $message);
})->with([
    ['loose-comparison', 'Loose comparison == performs implicit coercion'],
    ['cast', 'Casts perform implicit or explicit coercion'],
    ['concat', 'String concatenation performs implicit coercion'],
    ['string', 'String literals are not supported'],
    ['float', 'Floating-point literals are not supported'],
    ['type', 'Operator + cannot combine integer and boolean'],
    ['unknown', 'Unknown variable $unknown'],
]);

it('rejects ambiguous closure locations with a precise diagnostic', function (): void {
    $environment = new VariableEnvironment([new VariableBinding('x', ExpressionType::Integer)]);
    $first = fn($x) => $x === 1; $second = fn($x) => $x === 2;

    expect(fn() => (new SymbolicExpressionParser())->parse($first, $environment))
        ->toThrow(ParseException::class, 'Ambiguous closure location');

    expect(fn() => (new SymbolicExpressionParser())->parse($second, $environment))
        ->toThrow(ParseException::class, 'Place each property closure on its own line');
});

it('requires assumption and conclusion closures to be Boolean', function (): void {
    $bindings = [new VariableBinding('x', ExpressionType::Integer)];
    $assumption = fn($x) => 0 < $x;
    $bad = fn($x) => $x + 1;
    $parser = new PropertyParser();

    try {
        $parser->parse('bad', $bindings, $assumption, $bad);
        $this->fail('Expected a parse exception.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())->toContain('The that closure must evaluate to a Boolean expression.');
    }
});

it('does not reuse a cached AST after a same-size source rewrite', function (): void {
    $directory = Tools::buildDirectory('symbolic-parser-cache');
    $sourceFile = $directory . '/RewriteProperty.php';
    $source = "<?php\n\nreturn fn (\$x) => 0 < \$x;\n";
    $replacement = "<?php\n\nreturn fn (\$x) => 0 > \$x;\n";
    expect(strlen($replacement))->toBe(strlen($source));

    file_put_contents($sourceFile, $source);
    $mtime = filemtime($sourceFile);
    $bindings = new VariableEnvironment([new VariableBinding('x', ExpressionType::Integer)]);
    $parser = new SymbolicExpressionParser();

    $firstClosure = require $sourceFile;
    $first = $parser->parse($firstClosure, $bindings);
    expect($first)->toBeInstanceOf(BinaryExpression::class);
    expect($first->operator->value)->toBe('<');

    file_put_contents($sourceFile, $replacement);
    touch($sourceFile, (int) $mtime);
    clearstatcache(true, $sourceFile);
    expect(filesize($sourceFile))->toBe(strlen($source));
    expect(filemtime($sourceFile))->toBe($mtime);

    $secondClosure = require $sourceFile;
    $second = $parser->parse($secondClosure, $bindings);
    expect($second)->toBeInstanceOf(BinaryExpression::class);
    expect($second->operator->value)->toBe('>');
});
