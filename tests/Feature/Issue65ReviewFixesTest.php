<?php

declare(strict_types=1);

use Pest\Formal\Contract\ContractChecker;
use Pest\Formal\Contract\ContractInputGenerator;
use Pest\Formal\Contract\ContractRegistry;
use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Domain\ValueObjectMapping;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Expression\ThisExpression;
use Pest\Formal\Report\ContractEvidenceReporter;
use Pest\Formal\Verification\VerificationOutcomeStatus;
use PestFormalFixture\Issue65\Amount;
use PestFormalFixture\Issue65\BrokenConstructor;
use PestFormalFixture\Issue65\CorrectPercent;
use PestFormalFixture\Issue65\DefaultNoConstructor;
use PestFormalFixture\Issue65\InnerUnits;
use PestFormalFixture\Issue65\NestedOverflow;
use PestFormalFixture\Issue65\OptionalConstructorAmount;
use PestFormalFixture\Issue65\OuterUnits;
use PestFormalFixture\Issue65\Percent;
use PestFormalFixture\Issue65\RareAcceptedValue;
use PestFormalFixture\Issue65\Subtraction;

use function Pest\Formal\contract;

require_once __DIR__ . '/../../fixtures/contracts/Issue65ReviewContracts.php';

beforeEach(function (): void {
    ContractRegistry::resetDefault();
});

it('tries integer extremes in receiver, parameter and nested value-object fields and catches overflow', function (): void {
    $amount = (new MethodContractDiscovery())->discover(Amount::class, 'add');
    $inputs = (new ContractInputGenerator())->generate($amount, seed: 0);

    $hasMaxPlusOne = false;

    foreach ($inputs as $input) {
        $receiver = $input[ThisExpression::ASSIGNMENT_KEY]['units'] ?? null;
        $parameter = $input['o']['units'] ?? null;

        if (($receiver === PHP_INT_MAX && $parameter === 1)
            || ($receiver === 1 && $parameter === PHP_INT_MAX)) {
            $hasMaxPlusOne = true;
            break;
        }
    }

    expect($hasMaxPlusOne)->toBeTrue();

    $result = (new ContractChecker())->check(Amount::class, 'add', seed: 0);
    expect($result->isSuccessful())->toBeFalse($result->describe());
    expect($result->evidence->status)->toBe(VerificationOutcomeStatus::Refuted);
    expect($result->evidence->details['failure']['kind'])->toBe('php_error');
    expect($result->evidence->details['failure']['error'])->toContain('TypeError');

    $nestedRegistry = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(InnerUnits::class)->integer('units')->build($nestedRegistry);
    ValueObjectMapping::define(OuterUnits::class)->valueObject('inner', InnerUnits::class)->build($nestedRegistry);
    $nestedContract = (new MethodContractDiscovery(mappings: $nestedRegistry))->discover(NestedOverflow::class, 'bump');
    $nestedInputs = (new ContractInputGenerator(mappings: $nestedRegistry))->generate($nestedContract, seed: 0);
    expect(array_column(array_column($nestedInputs, 'outer'), 'inner'))
        ->toContain(['units' => PHP_INT_MAX]);

    $nested = (new ContractChecker(mappings: $nestedRegistry))->check(NestedOverflow::class, 'bump', seed: 0);
    expect($nested->isSuccessful())->toBeFalse();
    expect($nested->evidence->details['failure']['kind'])->toBe('php_error');
});

it('fails a broken constructor that throws a PHP Error while still discarding deliberate Exception refusals', function (): void {
    $result = (new ContractChecker())->check(BrokenConstructor::class, 'copy', seed: 0);

    expect($result->isSuccessful())->toBeFalse();
    expect($result->evidence->status)->toBe(VerificationOutcomeStatus::Refuted);
    expect($result->evidence->details['failure']['kind'])->toBe('php_error');
    expect($result->evidence->details['failure']['error'])->toContain('Call to undefined function undefined_issue65_review_function');
    expect($result->evidence->details['discardedSamples'])->toBe(0);

    $passing = (new ContractChecker())->check(CorrectPercent::class, 'rest', seed: 0);
    expect($passing->isSuccessful())->toBeTrue($passing->describe());
    expect($passing->evidence->details['discardedSamples'])->toBeGreaterThan(0);
});

it('uses default values for unmapped optional constructor parameters in reflected receivers', function (): void {
    $synthetic = (new ContractChecker())->check(OptionalConstructorAmount::class, 'read', seed: 0);
    expect($synthetic->isSuccessful())->toBeTrue($synthetic->describe());
    expect($synthetic->evidence->details['discardedSamples'])->toBe(0);
});

it('refuses passing a check with too few non-exhaustive inputs but passes exhaustive finite domains', function (): void {
    foreach (range(0, 9) as $seed) {
        $wrong = (new ContractChecker())->check(Percent::class, 'rest', seed: $seed);
        expect($wrong->isSuccessful())->toBeFalse("seed {$seed}");
        expect($wrong->evidence->status)->toBe(VerificationOutcomeStatus::Refuted, "seed {$seed}");
        expect($wrong->evidence->details['failure']['kind'])->toBe('postcondition', "seed {$seed}");

        $correct = (new ContractChecker())->check(CorrectPercent::class, 'rest', seed: $seed);
        expect($correct->isSuccessful())->toBeTrue($correct->describe());
        expect($correct->evidence->details['checkedSamples'])->toBeGreaterThanOrEqual(
            ContractEvidenceReporter::MINIMUM_CHECKED_SAMPLES,
        );
    }

    $tooFew = (new ContractChecker())->check(RareAcceptedValue::class, 'read', seed: 0);
    expect($tooFew->isSuccessful())->toBeFalse();
    expect($tooFew->evidence->status)->toBe(VerificationOutcomeStatus::Unsupported);
    expect($tooFew->evidence->details['exhaustiveDomain'])->toBeFalse();
    expect($tooFew->evidence->summary)
        ->toContain('Too few inputs')
        ->toContain('minimum=8');
});

it('checks a no-constructor receiver with a private default field and refuses closure $this while canonicalizing receiver form', function (): void {
    $result = (new ContractChecker())->check(DefaultNoConstructor::class, 'read', seed: 0);
    expect($result->isSuccessful())->toBeTrue($result->describe());
    expect($result->evidence->details['discardedSamples'])->toBe(0);
    expect($result->evidence->details['checkedSamples'])->toBe(1);
    expect($result->evidence->details['exhaustiveDomain'])->toBeTrue();

    $attribute = (new MethodContractDiscovery())->discover(Subtraction::class, 'sub');
    $closure = contract(Subtraction::class, 'sub')
        ->receiver('subject')
        ->ensures(fn($r, $subject, $a, $b) => $subject->sub($a, $b) === $a - $b)
        ->discover();
    expect($closure->fingerprint())->toBe($attribute->fingerprint());
    expect($closure->ensures[0]->format())->toBe('($this->sub($a, $b) === ($a - $b))');

    try {
        contract(Subtraction::class, 'sub')
            ->ensures(fn($r, $a, $b) => $this->sub($a, $b) === $a - $b)
            ->discover();
        $this->fail('Expected closure $this refusal.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())
            ->toContain('$this in a contract() closure')
            ->toContain('test object')
            ->toContain("->receiver('subject')");
    }
});
