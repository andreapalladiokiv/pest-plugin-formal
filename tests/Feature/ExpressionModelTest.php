<?php

declare(strict_types=1);

use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\BinaryOperator;
use Pest\Formal\Expression\BooleanLiteral;
use Pest\Formal\Expression\DuplicateBindingException;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\ExpressionTypeException;
use Pest\Formal\Expression\IntegerLiteral;
use Pest\Formal\Expression\UnknownVariableException;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Expression\VariableEnvironment;
use Pest\Formal\Expression\VariableReference;

it('models integer and boolean variables, literals, arithmetic, comparisons and conjunction', function (): void {
    $environment = new VariableEnvironment([
        new VariableBinding('captured', ExpressionType::Integer),
        new VariableBinding('refunded', ExpressionType::Integer),
        new VariableBinding('amount', ExpressionType::Integer),
        new VariableBinding('enabled', ExpressionType::Boolean),
    ]);

    $captured = $environment->reference('captured');
    $refunded = $environment->reference('refunded');
    $amount = $environment->reference('amount');

    $assumption = new BinaryExpression(
        BinaryOperator::And,
        new BinaryExpression(
            BinaryOperator::And,
            new BinaryExpression(BinaryOperator::LessOrEqual, new IntegerLiteral(0), $refunded),
            new BinaryExpression(BinaryOperator::LessOrEqual, $refunded, $captured),
        ),
        new BinaryExpression(
            BinaryOperator::And,
            new BinaryExpression(BinaryOperator::LessThan, new IntegerLiteral(0), $amount),
            new BinaryExpression(BinaryOperator::LessOrEqual, $amount, new BinaryExpression(BinaryOperator::Subtract, $captured, $refunded)),
        ),
    );
    $conclusion = new BinaryExpression(
        BinaryOperator::LessOrEqual,
        new BinaryExpression(BinaryOperator::Add, $refunded, $amount),
        $captured,
    );
    $guarded = new BinaryExpression(BinaryOperator::And, $assumption, $conclusion);

    expect($environment->check($assumption))->toBe(ExpressionType::Boolean);
    expect($environment->check($conclusion))->toBe(ExpressionType::Boolean);
    expect($environment->check($guarded))->toBe(ExpressionType::Boolean);
    expect((new BooleanLiteral(true))->type())->toBe(ExpressionType::Boolean);
    expect((new IntegerLiteral(-42))->type())->toBe(ExpressionType::Integer);
});

it('rejects duplicate variable bindings', function (): void {
    expect(fn () => new VariableEnvironment([
        new VariableBinding('x', ExpressionType::Integer),
        new VariableBinding('x', ExpressionType::Boolean),
    ]))->toThrow(DuplicateBindingException::class, 'Duplicate variable binding: x');
});

it('rejects references to unknown variable names', function (): void {
    $environment = new VariableEnvironment([
        new VariableBinding('captured', ExpressionType::Integer),
    ]);

    expect(fn () => $environment->check(new VariableReference('missing', ExpressionType::Integer)))
        ->toThrow(UnknownVariableException::class, 'Unknown variable: missing');
    expect(fn () => $environment->reference('missing'))
        ->toThrow(UnknownVariableException::class, 'Unknown variable: missing');
});

it('rejects type errors in operators and environments', function (): void {
    expect(fn () => new BinaryExpression(BinaryOperator::Add, new BooleanLiteral(true), new IntegerLiteral(1)))
        ->toThrow(ExpressionTypeException::class, 'Operator + cannot combine boolean and integer.');

    expect(fn () => new BinaryExpression(BinaryOperator::LessThan, new IntegerLiteral(1), new BooleanLiteral(false)))
        ->toThrow(ExpressionTypeException::class, 'Operator < cannot combine integer and boolean.');

    expect(fn () => new BinaryExpression(BinaryOperator::And, new IntegerLiteral(1), new BooleanLiteral(true)))
        ->toThrow(ExpressionTypeException::class, 'Operator && cannot combine integer and boolean.');

    $environment = new VariableEnvironment([
        new VariableBinding('flag', ExpressionType::Boolean),
    ]);

    expect(fn () => $environment->check(new VariableReference('flag', ExpressionType::Integer)))
        ->toThrow(ExpressionTypeException::class, 'Variable flag has type boolean, not integer.');
});

it('documents precedence and the boundary with PHP runtime arithmetic', function (): void {
    expect(BinaryOperator::Add->precedence())->toBeGreaterThan(BinaryOperator::LessThan->precedence());
    expect(BinaryOperator::LessThan->precedence())->toBeGreaterThan(BinaryOperator::And->precedence());

    $documentation = (string) file_get_contents(dirname(__DIR__, 2).'/docs/expressions.md');
    expect($documentation)->toContain('unbounded mathematical integers');
    expect($documentation)->toContain('Operator precedence');
    expect($documentation)->toContain('PHP runtime arithmetic');
});
