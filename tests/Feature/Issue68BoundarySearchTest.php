<?php

declare(strict_types=1);

use Pest\Formal\Contract\ContractBoundarySearch;
use Pest\Formal\Contract\ContractChecker;
use Pest\Formal\Domain\ValueObjectMapping;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Expression\ThisExpression;
use Pest\Formal\Tests\Support\Tools;
use PestFormalFixture\Issue68\AttributeRequiresBoundedWithoutExploration;
use PestFormalFixture\Issue68\AttributeRequiresNarrowGuardWithoutExploration;
use PestFormalFixture\Issue68\DiscountWithoutInvariant;
use PestFormalFixture\Issue68\InvariantBoundedWithoutExploration;
use PestFormalFixture\Issue68\LoggedDiscountWithoutInvariant;
use PestFormalFixture\Issue68\LoggedMultiFieldWithoutInvariant;
use PestFormalFixture\Issue68\LoggedSignedRangeWithoutInvariant;
use PestFormalFixture\Issue68\MultiFieldDiscountWithoutInvariant;
use PestFormalFixture\Issue68\ParameterDiscountConsumerWithoutInvariant;
use PestFormalFixture\Issue68\ParameterValueWithoutInvariant;

require_once __DIR__ . '/../../fixtures/contracts/Issue68BoundaryContracts.php';

beforeEach(function (): void {
    LoggedDiscountWithoutInvariant::reset();
    LoggedSignedRangeWithoutInvariant::reset();
    LoggedMultiFieldWithoutInvariant::reset();
    AttributeRequiresBoundedWithoutExploration::reset();
    AttributeRequiresNarrowGuardWithoutExploration::reset();
    InvariantBoundedWithoutExploration::reset();
});

it('fails the Discount example without Invariant for every seed 0 to 19', function (): void {
    $checker = new ContractChecker();

    foreach (range(0, 19) as $seed) {
        $result = $checker->check(DiscountWithoutInvariant::class, 'value', seed: $seed);
        expect($result->isSuccessful())->toBeFalse("seed {$seed}");
        expect($result->evidence->details['failure']['kind'])->toBe('postcondition', "seed {$seed}");
        expect($result->evidence->details['failure']['assignments'][ThisExpression::ASSIGNMENT_KEY]['percent'])
            ->toBeGreaterThan(90)
            ->toBeLessThanOrEqual(100);
    }
});

it('halves to both bounds of a single integer field and checks boundary neighbours', function (): void {
    $result = (new ContractChecker())->check(LoggedDiscountWithoutInvariant::class, 'value', seed: 0);

    expect($result->isSuccessful())->toBeTrue($result->describe());

    $boundSearch = $result->evidence->details['boundSearch'] ?? null;
    expect($boundSearch)->toBeArray();
    expect($boundSearch['performed'])->toBeTrue();
    expect($boundSearch['fields'])->toHaveCount(1);

    $field = $boundSearch['fields'][0];
    expect($field['path'])->toBe('$this.percent');
    expect($field['baseline'])->toBe(0);
    expect($field['lower']['accepted'])->toBe(0);
    expect($field['lower']['refused'])->toBe(-1);
    expect($field['upper']['accepted'])->toBe(100);
    expect($field['upper']['refused'])->toBe(101);
    expect($field['lower']['probes'])->toBeLessThanOrEqual(ContractBoundarySearch::MAX_HALVING_STEPS_PER_BOUND);
    expect($field['upper']['probes'])->toBeLessThanOrEqual(ContractBoundarySearch::MAX_HALVING_STEPS_PER_BOUND);
    expect($boundSearch['constructorCalls'])->toBeLessThanOrEqual(
        2 * ContractBoundarySearch::MAX_HALVING_STEPS_PER_BOUND
            + 2 * ContractBoundarySearch::MAX_ANCHOR_ATTEMPTS_PER_SIDE,
    );

    $seen = array_unique(LoggedDiscountWithoutInvariant::$calls);
    expect($seen)->toContain(-2, -1, 0, 1, 2, 98, 99, 100, 101, 102);
});

it('searches the lower and upper bounds near PHP integer extremes', function (): void {
    $result = (new ContractChecker())->check(LoggedSignedRangeWithoutInvariant::class, 'read', seed: 0);

    expect($result->isSuccessful())->toBeTrue($result->describe());

    $field = $result->evidence->details['boundSearch']['fields'][0] ?? null;
    expect($field)->toBeArray();
    expect($field['lower']['accepted'])->toBe(-5);
    expect($field['lower']['refused'])->toBe(-6);
    expect($field['upper']['accepted'])->toBe(5);
    expect($field['upper']['refused'])->toBe(6);
    expect($field['lower']['probes'])->toBeLessThanOrEqual(ContractBoundarySearch::MAX_HALVING_STEPS_PER_BOUND);
    expect($field['upper']['probes'])->toBeLessThanOrEqual(ContractBoundarySearch::MAX_HALVING_STEPS_PER_BOUND);

    $seen = array_unique(LoggedSignedRangeWithoutInvariant::$calls);
    expect($seen)->toContain(-6, -5, -4, -3, 3, 4, 5, 6);
});

it('searches both ends of every integer field with other fields kept at accepted values', function (): void {
    $result = (new ContractChecker())->check(LoggedMultiFieldWithoutInvariant::class, 'span', seed: 0);

    expect($result->isSuccessful())->toBeTrue($result->describe());

    $fields = $result->evidence->details['boundSearch']['fields'] ?? [];
    expect($fields)->toHaveCount(2);

    $byPath = [];
    foreach ($fields as $field) {
        $byPath[$field['path']] = $field;
    }

    expect($byPath['$this.a']['baseline'])->toBe(0);
    expect($byPath['$this.a']['lower']['accepted'])->toBe(0);
    expect($byPath['$this.a']['lower']['refused'])->toBe(-1);
    expect($byPath['$this.a']['upper']['accepted'])->toBe(100);
    expect($byPath['$this.a']['upper']['refused'])->toBe(101);
    expect($byPath['$this.b']['baseline'])->toBe(0);
    expect($byPath['$this.b']['lower']['accepted'])->toBe(-10);
    expect($byPath['$this.b']['lower']['refused'])->toBe(-11);
    expect($byPath['$this.b']['upper']['accepted'])->toBe(10);
    expect($byPath['$this.b']['upper']['refused'])->toBe(11);

    $calls = LoggedMultiFieldWithoutInvariant::$calls;
    expect($calls)->toContain(
        ['a' => 100, 'b' => 0],
        ['a' => 101, 'b' => 0],
        ['a' => 99, 'b' => 0],
        ['a' => 0, 'b' => 0],
        ['a' => -1, 'b' => 0],
        ['a' => 0, 'b' => -10],
        ['a' => 0, 'b' => -11],
        ['a' => 0, 'b' => 10],
        ['a' => 0, 'b' => 11],
    );
    expect($result->evidence->details['boundSearch']['constructorCalls'])->toBeLessThanOrEqual(
        2 * (2 * ContractBoundarySearch::MAX_HALVING_STEPS_PER_BOUND
            + 2 * ContractBoundarySearch::MAX_ANCHOR_ATTEMPTS_PER_SIDE),
    );

    foreach (range(0, 4) as $seed) {
        $wrong = (new ContractChecker())->check(MultiFieldDiscountWithoutInvariant::class, 'value', seed: $seed);
        expect($wrong->isSuccessful())->toBeFalse("seed {$seed}");
        expect($wrong->evidence->details['failure']['kind'])->toBe('postcondition', "seed {$seed}");
        $assignments = $wrong->evidence->details['failure']['assignments'][ThisExpression::ASSIGNMENT_KEY];
        expect($assignments['left'])->toBeGreaterThan(90)->toBeLessThanOrEqual(100);
        expect($assignments['right'])->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(100);
    }
});

it('halves bounds for value-object parameter fields without attributes', function (): void {
    $mappings = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(ParameterValueWithoutInvariant::class)
        ->integer('percent')
        ->build($mappings);
    $checker = new ContractChecker(mappings: $mappings);

    foreach (range(0, 4) as $seed) {
        $result = $checker->check(ParameterDiscountConsumerWithoutInvariant::class, 'value', seed: $seed);
        expect($result->isSuccessful())->toBeFalse("seed {$seed}");
        expect($result->evidence->details['failure']['kind'])->toBe('postcondition', "seed {$seed}");
        expect($result->evidence->details['failure']['assignments']['value']['percent'])
            ->toBeGreaterThan(90)
            ->toBeLessThanOrEqual(100);
    }

    $field = $checker->check(ParameterDiscountConsumerWithoutInvariant::class, 'value', seed: 0)
        ->evidence->details['boundSearch']['fields'][0] ?? null;
    expect($field['path'] ?? null)->toBe('value.percent');
    expect($field['lower']['accepted'] ?? null)->toBe(0);
    expect($field['lower']['refused'] ?? null)->toBe(-1);
    expect($field['upper']['accepted'] ?? null)->toBe(100);
    expect($field['upper']['refused'] ?? null)->toBe(101);
});

it('uses Invariant and constructor Requires bounds without exploratory search', function (): void {
    $checker = new ContractChecker();

    $requires = $checker->check(AttributeRequiresBoundedWithoutExploration::class, 'read', seed: 0);
    expect($requires->isSuccessful())->toBeTrue($requires->describe());
    expect($requires->evidence->details)->not->toHaveKey('boundSearch');
    expect(AttributeRequiresBoundedWithoutExploration::$calls)
        ->toHaveCount($requires->evidence->details['checkedSamples'] + ($requires->evidence->details['discardedSamples'] ?? 0));
    foreach (AttributeRequiresBoundedWithoutExploration::$calls as $value) {
        expect($value)->toBeGreaterThanOrEqual(10)->toBeLessThanOrEqual(20);
    }

    AttributeRequiresNarrowGuardWithoutExploration::reset();
    $narrow = $checker->check(AttributeRequiresNarrowGuardWithoutExploration::class, 'read', seed: 0);
    expect($narrow->isSuccessful())->toBeTrue($narrow->describe());
    expect($narrow->evidence->details)->not->toHaveKey('boundSearch');
    expect($narrow->evidence->details['discardedSamples'])->toBeGreaterThan(0);
    expect(AttributeRequiresNarrowGuardWithoutExploration::$calls)
        ->toHaveCount($narrow->evidence->details['checkedSamples'] + $narrow->evidence->details['discardedSamples']);

    $invariant = $checker->check(InvariantBoundedWithoutExploration::class, 'read', seed: 0);
    expect($invariant->isSuccessful())->toBeTrue($invariant->describe());
    expect($invariant->evidence->details)->not->toHaveKey('boundSearch');
    expect(InvariantBoundedWithoutExploration::$calls)
        ->toHaveCount($invariant->evidence->details['checkedSamples'] + ($invariant->evidence->details['discardedSamples'] ?? 0));
    foreach (InvariantBoundedWithoutExploration::$calls as $value) {
        expect($value)->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(100);
    }
});

it('makes the halving search and its constructor call count deterministic for a seed', function (): void {
    $checker = new ContractChecker();

    LoggedDiscountWithoutInvariant::reset();
    $first = $checker->check(LoggedDiscountWithoutInvariant::class, 'value', seed: 7);
    $firstCalls = LoggedDiscountWithoutInvariant::$calls;
    $firstSearch = $first->evidence->details['boundSearch'] ?? null;

    LoggedDiscountWithoutInvariant::reset();
    $other = $checker->check(LoggedDiscountWithoutInvariant::class, 'value', seed: 3);
    expect($other->isSuccessful())->toBeTrue($other->describe());

    LoggedDiscountWithoutInvariant::reset();
    $second = $checker->check(LoggedDiscountWithoutInvariant::class, 'value', seed: 7);
    $secondCalls = LoggedDiscountWithoutInvariant::$calls;
    $secondSearch = $second->evidence->details['boundSearch'] ?? null;

    expect($second->isSuccessful())->toBeTrue($second->describe());
    expect($secondCalls)->toBe($firstCalls);
    expect($secondSearch)->toBe($firstSearch);
    expect($second->inputCount)->toBe($first->inputCount);
    expect($firstSearch['constructorCalls'])->toBeLessThanOrEqual(
        2 * ContractBoundarySearch::MAX_HALVING_STEPS_PER_BOUND
            + 2 * ContractBoundarySearch::MAX_ANCHOR_ATTEMPTS_PER_SIDE,
    );

    LoggedDiscountWithoutInvariant::reset();
    $seed7Wrong = $checker->check(DiscountWithoutInvariant::class, 'value', seed: 7);
    expect($seed7Wrong->isSuccessful())->toBeFalse();
    expect($seed7Wrong->evidence->details['failure']['assignments'][ThisExpression::ASSIGNMENT_KEY])
        ->toBe(['percent' => 91]);
});

it('documents that attribute-free search finds only edges of one continuous range', function (): void {
    $contracts = file_get_contents(Tools::root() . '/docs/contracts.md');
    $evidence = file_get_contents(Tools::root() . '/docs/evidence.md');

    expect($contracts)->toBeString()
        ->toContain('one continuous range')
        ->toContain('even numbers');
    expect($evidence)->toBeString()
        ->toContain('one continuous range')
        ->toContain('even numbers');
});
