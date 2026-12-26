<?php

declare(strict_types=1);

use Pest\Formal\Source\PhpRuntimeSnapshot;
use Pest\Formal\Source\PhpTargetPlatform;
use Pest\Formal\Source\SourceTranslationAssessment;
use Pest\Formal\Source\TranslationDecision;
use Pest\Formal\Tests\Support\Tools;

function phpSemanticsObservations(): array
{
    $fixture = Tools::root() . '/fixtures/php-semantics';
    $process = Tools::run([PHP_BINARY, $fixture . '/observe.php'], Tools::root(), 60);

    expect($process->getExitCode())->toBe(0, $process->getOutput() . $process->getErrorOutput());

    $decoded = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($decoded)->toBeArray();

    return $decoded;
}

it('declares the PHP 8.4 64-bit target platform and rejects other targets', function (): void {
    $platform = PhpTargetPlatform::declared();

    expect(PhpTargetPlatform::TARGET)->toBe('php-8.4-64bit');
    expect($platform->intBits)->toBe(64);
    expect($platform->intMin)->toBe(PHP_INT_MIN);
    expect($platform->intMax)->toBe(PHP_INT_MAX);
    expect($platform->intMin)->toBe(-PHP_INT_MAX - 1);
    expect($platform->intMax)->toBe(9223372036854775807);
    expect($platform->strictTypes)->toBeTrue();
    expect($platform->matchesRuntime())->toBeTrue();
    expect($platform->describe())->toContain('PHP 8.4')->toContain('strict_types=1');

    expect(fn() => new PhpTargetPlatform(phpSeries: '8.3'))
        ->toThrow(InvalidArgumentException::class, 'Unsupported PHP target series');
    expect(fn() => new PhpTargetPlatform(intBits: 32))
        ->toThrow(InvalidArgumentException::class, 'signed 64-bit');
    expect(fn() => new PhpTargetPlatform(strictTypes: false))
        ->toThrow(InvalidArgumentException::class, 'strict_types=1');
});

it('rejects runtimes that do not match the declared PHP 8.4 64-bit target', function (): void {
    $platform = PhpTargetPlatform::declared();
    expect($platform->intMin)->toBe(-9223372036854775807 - 1);
    expect($platform->intMax)->toBe(9223372036854775807);
    expect($platform->matchesRuntime())->toBeTrue();
    $platform->assertRuntimeMatches();

    $wrongVersion = new PhpTargetPlatform(runtime: new PhpRuntimeSnapshot(
        phpVersion: '8.3.6',
        intSize: 8,
        intMin: PhpTargetPlatform::INT_MIN_VALUE,
        intMax: PhpTargetPlatform::INT_MAX_VALUE,
    ));
    expect($wrongVersion->matchesRuntime())->toBeFalse();
    expect(fn() => $wrongVersion->assertRuntimeMatches())
        ->toThrow(RuntimeException::class, 'does not match the declared target');
    expect(fn() => new SourceTranslationAssessment(platform: $wrongVersion))
        ->toThrow(RuntimeException::class, 'does not match the declared target');

    $wrongBounds = new PhpTargetPlatform(runtime: new PhpRuntimeSnapshot(
        phpVersion: PHP_VERSION,
        intSize: 8,
        intMin: PhpTargetPlatform::INT_MIN_VALUE + 1,
        intMax: PhpTargetPlatform::INT_MAX_VALUE,
    ));
    expect($wrongBounds->matchesRuntime())->toBeFalse();
    expect(fn() => new SourceTranslationAssessment(platform: $wrongBounds))
        ->toThrow(RuntimeException::class, 'does not match the declared target');

    $current = SourceTranslationAssessment::current();
    expect($current->platform->matchesRuntime())->toBeTrue();
});

it('observes PHP integer bounds, overflow promotion, strict typing and exception paths', function (): void {
    $observed = phpSemanticsObservations();

    expect(str_starts_with($observed['phpVersion'], '8.4.'))->toBeTrue();
    expect($observed['phpIntSize'])->toBe(8);
    expect($observed['phpIntMin'])->toBe('-9223372036854775808');
    expect($observed['phpIntMax'])->toBe('9223372036854775807');

    expect($observed['subtraction_basic'])->toMatchArray(['status' => 'value', 'type' => 'int', 'value' => '4']);

    expect($observed['subtraction_underflow_return_type']['status'])->toBe('exception');
    expect($observed['subtraction_underflow_return_type']['class'])->toBe('TypeError');
    expect($observed['subtraction_underflow_return_type']['message'])->toContain('Return value must be of type int, float returned');

    expect($observed['subtraction_underflow_untyped'])->toMatchArray(['status' => 'value', 'type' => 'float']);
    expect($observed['subtraction_overflow_untyped'])->toMatchArray(['status' => 'value', 'type' => 'float']);

    expect($observed['subtraction_strict_string_arguments']['status'])->toBe('exception');
    expect($observed['subtraction_strict_string_arguments']['class'])->toBe('TypeError');
    expect($observed['subtraction_strict_string_arguments']['message'])->toContain('must be of type int, string given');

    expect($observed['average_basic'])->toMatchArray(['status' => 'value', 'type' => 'int', 'value' => '5']);

    expect($observed['average_overflow_sum_fits_average']['status'])->toBe('exception');
    expect($observed['average_overflow_sum_fits_average']['class'])->toBe('TypeError');
    expect($observed['average_overflow_sum_fits_average']['message'])->toContain('intdiv(): Argument #1 ($num1) must be of type int, float given');

    expect($observed['average_overflow_untyped'])->toMatchArray(['status' => 'value', 'type' => 'float']);
    expect($observed['average_overflow_untyped']['value'])->toBe('9.2233720368547758e+18');

    expect($observed['division_basic'])->toMatchArray(['status' => 'value', 'type' => 'int', 'value' => '3']);
    expect($observed['division_by_zero']['status'])->toBe('exception');
    expect($observed['division_by_zero']['class'])->toBe('DivisionByZeroError');
    expect($observed['division_min_by_negative_one']['status'])->toBe('exception');
    expect($observed['division_min_by_negative_one']['class'])->toBe('ArithmeticError');
    expect($observed['division_min_by_negative_one']['message'])->toContain('Division of PHP_INT_MIN by -1 is not an integer');
});

it('records the no-go source translation decision, supported syntax and fail-closed policy', function (): void {
    $assessment = SourceTranslationAssessment::current();

    expect($assessment->decision)->toBe(TranslationDecision::NoGo);
    expect($assessment->isApproved())->toBeFalse();
    expect($assessment->supportsSourceTranslation())->toBeFalse();
    expect($assessment->supportedSyntax())->toBe([]);
    expect(SourceTranslationAssessment::CANDIDATE_SOURCE_SYNTAX)->not->toBeEmpty();
    expect(SourceTranslationAssessment::REJECTED_SOURCE_SYNTAX)->toContain('loose comparisons (==, !=) and all casts');
    expect(SourceTranslationAssessment::TRUSTED_COMPONENTS)->toContain('nikic/php-parser AST parsing without executing user source');
    expect(SourceTranslationAssessment::FAIL_CLOSED_RULES)->toContain('no method is translated while the decision is no_go; callers receive unsupported');
    expect($assessment->describe())->toContain('Decision: no_go');
    expect($assessment->describe())->toContain('PHP 8.4');

    $adr = (string) file_get_contents(Tools::root() . '/docs/adr/0001-php-source-translation.md');

    expect($adr)->toContain('NO-GO');
    expect($adr)->toContain('PHP 8.4');
    expect($adr)->toContain('-9223372036854775808');
    expect($adr)->toContain('9223372036854775807');
    expect($adr)->toContain('overflow promotion');
    expect($adr)->toContain('strict_types=1');
    expect($adr)->toContain('ArithmeticError');
    expect($adr)->toContain('DivisionByZeroError');
    expect($adr)->toContain('TypeError');
    expect($adr)->toContain('Restricted source subset considered');
    expect($adr)->toContain('Trusted components');
    expect($adr)->toContain('Fail-closed behavior');
    expect($adr)->toContain('average');
    expect($adr)->toContain('subtraction');
    expect($adr)->toContain('Decision');
});
