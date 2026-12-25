<?php

declare(strict_types=1);

use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Semantics\DeclaredSemantics;
use Pest\Formal\Source\PhpTargetPlatform;
use Pest\Formal\Verification\VerificationOutcome;
use Pest\Formal\Verification\VerificationOutcomeStatus;
use Pest\Formal\Verification\VerificationResult;
use Pest\Formal\Verification\VerificationStatus;
use Pest\Formal\Witness\InvalidWitnessException;
use Pest\Formal\Witness\PropertyIdentity;
use Pest\Formal\Witness\ReproducibilityMetadata;
use Pest\Formal\Witness\StaleWitnessException;
use Pest\Formal\Witness\Witness;
use Pest\Formal\Witness\WitnessSemantics;

function witnessProperty(bool $withFlag = true): Pest\Formal\Dsl\PropertySpecification
{
    $bindings = [
        new VariableBinding('a', ExpressionType::Integer),
        new VariableBinding('b', ExpressionType::Integer),
    ];

    if ($withFlag) {
        $bindings[] = new VariableBinding('flag', ExpressionType::Boolean);

        return (new PropertyParser)->parse(
            'large integer witness',
            $bindings,
            fn ($a, $b, $flag) => $flag && 0 <= $b,
            fn ($a, $b, $flag) => $a - $b < $a,
        );
    }

    return (new PropertyParser)->parse(
        'integer witness',
        $bindings,
        fn ($a, $b) => 0 <= $b,
        fn ($a, $b) => $a - $b < $a,
    );
}

function witnessMetadata(): ReproducibilityMetadata
{
    return new ReproducibilityMetadata(
        generator: 'bounded-search',
        targetPlatform: PhpTargetPlatform::TARGET,
        solverVersion: null,
        seed: 42,
        options: ['maxAssignments' => 100000, 'ordered' => true],
    );
}

it('defines the seven verification outcome statuses and maps Lean statuses', function (): void {
    expect(array_map(static fn (VerificationOutcomeStatus $s): string => $s->value, VerificationOutcomeStatus::cases()))
        ->toBe(['proven', 'specification_consistent', 'refuted', 'unknown', 'timeout', 'unsupported', 'invalid_specification']);

    expect(VerificationOutcomeStatus::fromVerificationStatus(VerificationStatus::Verified))
        ->toBe(VerificationOutcomeStatus::Proven);
    expect(VerificationOutcomeStatus::fromVerificationStatus(VerificationStatus::Timeout))
        ->toBe(VerificationOutcomeStatus::Timeout);
    expect(VerificationOutcomeStatus::fromVerificationStatus(VerificationStatus::MissingToolchain))
        ->toBe(VerificationOutcomeStatus::Unsupported);
    expect(VerificationOutcomeStatus::fromVerificationStatus(VerificationStatus::ProcessFailure))
        ->toBe(VerificationOutcomeStatus::Unsupported);
    expect(VerificationOutcomeStatus::fromVerificationStatus(VerificationStatus::ProofFailed))
        ->toBe(VerificationOutcomeStatus::Unknown);
    expect(VerificationOutcomeStatus::fromVerificationStatus(VerificationStatus::ElaborationFailed))
        ->toBe(VerificationOutcomeStatus::Unknown);
    expect(VerificationOutcomeStatus::fromVerificationStatus(VerificationStatus::StatementMismatch))
        ->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect(VerificationOutcomeStatus::fromVerificationStatus(VerificationStatus::ContradictoryAssumptions))
        ->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect(VerificationOutcomeStatus::fromVerificationStatus(VerificationStatus::DisallowedAxiom))
        ->toBe(VerificationOutcomeStatus::InvalidSpecification);

    $property = witnessProperty();
    $timeout = VerificationOutcome::fromVerificationResult(
        new VerificationResult(VerificationStatus::Timeout, 'Formal', 'Formal.x'),
        PropertyIdentity::fromSpecification($property),
    );
    expect($timeout->status)->toBe(VerificationOutcomeStatus::Timeout);
    expect($timeout->isProven())->toBeFalse();
    expect($timeout->isRefuted())->toBeFalse();
    expect($timeout->describe())->toContain('timeout');

    $failed = VerificationOutcome::fromVerificationResult(
        new VerificationResult(VerificationStatus::ProofFailed, 'Generated', 'Generated.obligation_x'),
        PropertyIdentity::fromSpecification($property),
    );
    expect($failed->status)->toBe(VerificationOutcomeStatus::Unknown);
    expect($failed->isRefuted())->toBeFalse();
});

it('round-trips versioned witnesses with typed assignments and large signed integers losslessly', function (): void {
    $property = witnessProperty();
    $witness = Witness::forProperty(
        $property,
        [
            'a' => PHP_INT_MIN,
            'b' => PHP_INT_MAX,
            'flag' => true,
        ],
        witnessMetadata(),
    );

    expect(Witness::FORMAT)->toBe('pest-formal-witness');
    expect(Witness::VERSION)->toBe(1);
    expect($witness->semantics->name)->toBe(DeclaredSemantics::NAME);
    expect($witness->semantics->version)->toBe(DeclaredSemantics::VERSION);
    expect($witness->values())->toBe(['a' => PHP_INT_MIN, 'b' => PHP_INT_MAX, 'flag' => true]);
    expect($witness->assignment('a')->type)->toBe(ExpressionType::Integer);
    expect($witness->assignment('flag')->type)->toBe(ExpressionType::Boolean);
    expect($witness->isFreshFor($property))->toBeTrue();

    $json = $witness->toJson();
    expect($json)->toContain('"format":"pest-formal-witness"');
    expect($json)->toContain('"version":1');
    expect($json)->toContain('"-9223372036854775808"');
    expect($json)->toContain('"9223372036854775807"');
    expect($json)->toContain('"type":"integer"');
    expect($json)->toContain('"type":"boolean"');
    expect($json)->toContain('"solverVersion":null');
    expect($json)->toContain('"seed":42');
    expect($json)->toContain('"bindings":[{"name":"a","type":"integer"},{"name":"b","type":"integer"},{"name":"flag","type":"boolean"}]');
    expect($json)->not->toContain('E+');

    $decoded = Witness::fromJson($json, $property);
    expect($decoded->values())->toBe($witness->values());
    expect($decoded->toJson())->toBe($json);
    expect($decoded->property->fingerprint)->toBe($witness->property->fingerprint);
    expect($decoded->reproducibility->generator)->toBe('bounded-search');
    expect($decoded->reproducibility->targetPlatform)->toBe(PhpTargetPlatform::TARGET);
    expect($decoded->reproducibility->options)->toBe(['maxAssignments' => 100000, 'ordered' => true]);

    $otherLarge = Witness::forProperty(
        witnessProperty(false),
        ['a' => -9007199254740993, 'b' => 9007199254740993],
        witnessMetadata(),
    );
    $roundTripped = Witness::fromJson($otherLarge->toJson(), witnessProperty(false));
    expect($roundTripped->values())->toBe(['a' => -9007199254740993, 'b' => 9007199254740993]);
    expect($roundTripped->toJson())->toBe($otherLarge->toJson());
});

it('rejects incomplete, malformed, duplicate or mistyped witnesses', function (): void {
    $property = witnessProperty();
    $witness = Witness::forProperty($property, ['a' => 1, 'b' => 2, 'flag' => false], witnessMetadata());
    $valid = json_decode($witness->toJson(), true, 512, JSON_THROW_ON_ERROR);

    foreach (['format', 'version', 'property', 'semantics', 'assignments', 'reproducibility'] as $key) {
        $broken = $valid;
        unset($broken[$key]);
        expect(fn () => Witness::fromArray($broken))->toThrow(InvalidWitnessException::class, "Missing witness field: {$key}");
    }

    $badFormat = $valid;
    $badFormat['format'] = 'other';
    expect(fn () => Witness::fromArray($badFormat))->toThrow(InvalidWitnessException::class, 'Unsupported witness format');

    $badVersion = $valid;
    $badVersion['version'] = 2;
    expect(fn () => Witness::fromArray($badVersion))->toThrow(InvalidWitnessException::class, 'Unsupported witness version');

    $missingAssignment = $valid;
    array_pop($missingAssignment['assignments']);
    expect(fn () => Witness::fromArray($missingAssignment))
        ->toThrow(InvalidWitnessException::class, 'Witness is incomplete: missing assignment for variable flag');
    expect(fn () => Witness::fromArray($missingAssignment, $property))
        ->toThrow(InvalidWitnessException::class, 'Witness is incomplete: missing assignment for variable flag');

    $missingBindings = $valid;
    unset($missingBindings['property']['bindings']);
    expect(fn () => Witness::fromArray($missingBindings))
        ->toThrow(InvalidWitnessException::class, 'Missing property.bindings.');

    $unknownAssignment = $valid;
    $unknownAssignment['assignments'][] = ['name' => 'extra', 'type' => 'integer', 'value' => '1'];
    expect(fn () => Witness::fromArray($unknownAssignment, $property))
        ->toThrow(InvalidWitnessException::class, 'references unknown variable: extra');

    $duplicate = $valid;
    $duplicate['assignments'][] = $duplicate['assignments'][0];
    expect(fn () => Witness::fromArray($duplicate))->toThrow(InvalidWitnessException::class, 'Duplicate witness assignment');

    $numericValue = $valid;
    $numericValue['assignments'][0]['value'] = 1;
    expect(fn () => Witness::fromArray($numericValue))
        ->toThrow(InvalidWitnessException::class, 'canonical decimal string');

    $floatLike = $valid;
    $floatLike['assignments'][0]['value'] = '1.0';
    expect(fn () => Witness::fromArray($floatLike))
        ->toThrow(InvalidWitnessException::class, 'canonical decimal string');

    $outOfRange = $valid;
    $outOfRange['assignments'][0]['value'] = '9223372036854775808';
    expect(fn () => Witness::fromArray($outOfRange))
        ->toThrow(InvalidWitnessException::class, 'outside the supported 64-bit PHP integer range');

    $negativeZero = $valid;
    $negativeZero['assignments'][0]['value'] = '-0';
    expect(fn () => Witness::fromArray($negativeZero))
        ->toThrow(InvalidWitnessException::class, 'canonical decimal integer');

    $wrongType = $valid;
    $wrongType['assignments'][2] = ['name' => 'flag', 'type' => 'integer', 'value' => '1'];
    expect(fn () => Witness::fromArray($wrongType, $property))
        ->toThrow(InvalidWitnessException::class, 'has the wrong type');

    $missingMetadata = $valid;
    unset($missingMetadata['reproducibility']['targetPlatform']);
    expect(fn () => Witness::fromArray($missingMetadata))
        ->toThrow(InvalidWitnessException::class, 'Missing reproducibility.targetPlatform');

    expect(fn () => Witness::fromJson('{not json'))->toThrow(InvalidWitnessException::class, 'Invalid witness JSON');
    expect(fn () => Witness::forProperty($property, ['a' => 1, 'b' => 2], witnessMetadata()))
        ->toThrow(InvalidWitnessException::class, 'missing assignment for variable flag');
    expect(fn () => Witness::forProperty($property, ['a' => 1, 'b' => 2, 'flag' => false, 'extra' => 1], witnessMetadata()))
        ->toThrow(InvalidWitnessException::class, 'unknown variable: extra');
    expect(fn () => Witness::forProperty($property, ['a' => '1', 'b' => 2, 'flag' => false], witnessMetadata()))
        ->toThrow(InvalidWitnessException::class, 'must be an integer');
});

it('rejects stale witnesses when the property, semantics or identity changes', function (): void {
    $property = witnessProperty();
    $witness = Witness::forProperty($property, ['a' => 1, 'b' => 2, 'flag' => true], witnessMetadata());

    $changedBindings = [
        new VariableBinding('a', ExpressionType::Integer),
        new VariableBinding('b', ExpressionType::Integer),
        new VariableBinding('flag', ExpressionType::Boolean),
    ];
    $changedProperty = (new PropertyParser)->parse(
        'large integer witness',
        $changedBindings,
        fn ($a, $b, $flag) => $flag && 0 <= $b,
        fn ($a, $b, $flag) => $a - $b <= $a,
    );

    expect(fn () => $witness->assertMatches($changedProperty))
        ->toThrow(StaleWitnessException::class, 'stale for property');
    expect($witness->isFreshFor($changedProperty))->toBeFalse();
    expect(fn () => Witness::fromJson($witness->toJson(), $changedProperty))
        ->toThrow(StaleWitnessException::class, 'stale for property');

    $renamed = (new PropertyParser)->parse(
        'renamed property',
        $changedBindings,
        fn ($a, $b, $flag) => $flag && 0 <= $b,
        fn ($a, $b, $flag) => $a - $b < $a,
    );
    expect(fn () => $witness->assertMatches($renamed))
        ->toThrow(StaleWitnessException::class, 'stale for property');

    $valid = json_decode($witness->toJson(), true, 512, JSON_THROW_ON_ERROR);
    $staleSemantics = $valid;
    $staleSemantics['semantics'] = ['name' => DeclaredSemantics::NAME, 'version' => 99];
    expect(fn () => Witness::fromArray($staleSemantics))
        ->toThrow(StaleWitnessException::class, 'semantics');

    $staleIdentity = $valid;
    $staleIdentity['property']['fingerprint'] = str_repeat('0', 64);
    expect(fn () => Witness::fromArray($staleIdentity, $property))
        ->toThrow(StaleWitnessException::class, 'stale for property');

    $staleAlgorithm = $valid;
    $staleAlgorithm['property']['algorithm'] = 'md5';
    expect(fn () => Witness::fromArray($staleAlgorithm))
        ->toThrow(StaleWitnessException::class, 'Unsupported property identity algorithm');

    expect(fn () => new WitnessSemantics('other-semantics', 1))->not->toThrow(Throwable::class);
    expect((new WitnessSemantics('other-semantics', 1))->isCurrent())->toBeFalse();
    expect(fn () => new PropertyIdentity('name', 'not-a-hash'))->toThrow(InvalidArgumentException::class);
});

it('constructs outcomes with witnesses only for refuted and validates freshness', function (): void {
    $property = witnessProperty();
    $witness = Witness::forProperty($property, ['a' => 1, 'b' => 2, 'flag' => true], witnessMetadata());

    $refuted = VerificationOutcome::refuted($property, $witness);
    expect($refuted->status)->toBe(VerificationOutcomeStatus::Refuted);
    expect($refuted->isRefuted())->toBeTrue();
    expect($refuted->hasWitness())->toBeTrue();
    expect($refuted->witness)->toBe($witness);
    expect($refuted->toArray()['status'])->toBe('refuted');
    expect($refuted->toArray()['witness']['format'])->toBe(Witness::FORMAT);

    $proven = VerificationOutcome::proven($property, 'checked by Lean');
    expect($proven->isProven())->toBeTrue();
    expect($proven->hasWitness())->toBeFalse();
    expect($proven->toArray()['witness'])->toBeNull();

    expect(fn () => new VerificationOutcome(VerificationOutcomeStatus::Refuted))->toThrow(InvalidArgumentException::class, 'requires a witness');
    expect(fn () => new VerificationOutcome(VerificationOutcomeStatus::Proven, null, $witness))->toThrow(InvalidArgumentException::class, 'Only a refuted outcome');
    expect(fn () => VerificationOutcome::refuted(witnessProperty(false), $witness))->toThrow(StaleWitnessException::class);

    foreach ([
        VerificationOutcome::unknown($property),
        VerificationOutcome::timeout($property),
        VerificationOutcome::unsupported($property),
        VerificationOutcome::invalidSpecification($property),
    ] as $outcome) {
        expect($outcome->hasWitness())->toBeFalse();
        expect($outcome->isProven())->toBeFalse();
        expect($outcome->isRefuted())->toBeFalse();
    }
});

it('round-trips actual enum cases in versioned witness assignments and rejects invalid enum bindings', function (): void {
    require_once __DIR__.'/../../fixtures/domain/PaymentState.php';

    $property = (new Pest\Formal\Dsl\PropertyParser)->parse(
        'enum witness round-trip',
        [Pest\Formal\Dsl\VariableDeclaration::finiteEnum(PestFormalFixture\Domain\PaymentState::class)->bind('state')],
        fn ($state) => $state === PestFormalFixture\Domain\PaymentState::Pending,
        fn ($state) => $state !== PestFormalFixture\Domain\PaymentState::Pending,
    );
    $witness = Witness::forProperty(
        $property,
        ['state' => PestFormalFixture\Domain\PaymentState::Pending],
        witnessMetadata(),
    );

    expect($witness->values())->toBe(['state' => PestFormalFixture\Domain\PaymentState::Pending]);
    expect($witness->assignment('state')->type)->toBe(ExpressionType::Enum);
    expect($witness->property->toArray()['bindings'][0]['enumClass'])
        ->toBe(PestFormalFixture\Domain\PaymentState::class);

    $json = $witness->toJson();
    expect($json)->toContain('"type":"enum"')
        ->toContain('"format":"pest-formal-enum-case"')
        ->toContain('"version":1')
        ->toContain('"case":"Pending"');
    expect(json_decode($json, true, 512, JSON_THROW_ON_ERROR)['assignments'][0]['value']['enumClass'])
        ->toBe(PestFormalFixture\Domain\PaymentState::class);

    $decoded = Witness::fromJson($json, $property);
    expect($decoded->values())->toBe(['state' => PestFormalFixture\Domain\PaymentState::Pending]);
    expect($decoded->toJson())->toBe($json);
    expect(Witness::fromJson($json)->values())->toBe(['state' => PestFormalFixture\Domain\PaymentState::Pending]);

    expect(fn () => Witness::forProperty($property, ['state' => true], witnessMetadata()))
        ->toThrow(InvalidWitnessException::class, 'must be an actual enum case');
    expect(fn () => Witness::forProperty($property, ['state' => 1], witnessMetadata()))
        ->toThrow(InvalidWitnessException::class, 'must be an actual enum case');
    expect(fn () => Witness::forProperty($property, ['state' => 'PaymentState::Pending'], witnessMetadata()))
        ->toThrow(InvalidWitnessException::class, 'must be an actual enum case');


    expect(fn () => Witness::forProperty(
        $property,
        ['state' => PestFormalFixture\Domain\OtherState::Open],
        witnessMetadata(),
    ))->toThrow(InvalidWitnessException::class, 'must be an enum case of');

    $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    $otherClassData = $data;
    $otherClassData['assignments'][0]['value']['enumClass'] = PestFormalFixture\Domain\OtherState::class;
    $otherClassData['assignments'][0]['value']['case'] = 'Open';
    expect(fn () => Witness::fromJson(json_encode($otherClassData, JSON_THROW_ON_ERROR), $property))
        ->toThrow(InvalidWitnessException::class, 'must be an enum case of');

    $boolData = $data;
    $boolData['assignments'][0]['value'] = true;
    expect(fn () => Witness::fromArray($boolData))
        ->toThrow(InvalidWitnessException::class, 'enum-case object');

    $badFormat = $data;
    $badFormat['assignments'][0]['value']['format'] = 'other-enum-format';
    expect(fn () => Witness::fromArray($badFormat))
        ->toThrow(InvalidWitnessException::class, 'Unsupported enum assignment format');

    $badVersion = $data;
    $badVersion['assignments'][0]['value']['version'] = 2;
    expect(fn () => Witness::fromArray($badVersion))
        ->toThrow(InvalidWitnessException::class, 'Unsupported enum assignment version');

    $unknownClass = $data;
    $unknownClass['assignments'][0]['value']['enumClass'] = 'No\\Such\\EnumClass';
    expect(fn () => Witness::fromArray($unknownClass))
        ->toThrow(InvalidWitnessException::class, 'Unknown enum class');

    $unknownCase = $data;
    $unknownCase['assignments'][0]['value']['case'] = 'NoSuchCase';
    expect(fn () => Witness::fromArray($unknownCase))
        ->toThrow(InvalidWitnessException::class, 'Unknown case');

    $extra = $data;
    $extra['assignments'][0]['value']['extra'] = true;
    expect(fn () => Witness::fromArray($extra))
        ->toThrow(InvalidWitnessException::class, 'exactly format, version, enumClass and case');
});

it('reports malformed witness identity, semantics and metadata as InvalidWitnessException', function (): void {
    $property = witnessProperty();
    $witness = Witness::forProperty($property, ['a' => 1, 'b' => 2, 'flag' => true], witnessMetadata());
    $valid = json_decode($witness->toJson(), true, 512, JSON_THROW_ON_ERROR);

    $badFingerprint = $valid;
    $badFingerprint['property']['fingerprint'] = 'bad';

    try {
        Witness::fromArray($badFingerprint);
        $this->fail('Expected malformed fingerprint to be rejected.');
    } catch (InvalidWitnessException $exception) {
        expect($exception::class)->toBe(InvalidWitnessException::class);
        expect($exception->getMessage())->toContain('fingerprint');
    }

    $badFingerprintLength = $valid;
    $badFingerprintLength['property']['fingerprint'] = str_repeat('a', 63);
    expect(fn () => Witness::fromArray($badFingerprintLength))
        ->toThrow(InvalidWitnessException::class, '64 lowercase hex');

    $badSemanticsVersion = $valid;
    $badSemanticsVersion['semantics']['version'] = 0;

    try {
        Witness::fromArray($badSemanticsVersion);
        $this->fail('Expected zero semantics version to be rejected.');
    } catch (InvalidWitnessException $exception) {
        expect($exception::class)->toBe(InvalidWitnessException::class);
        expect($exception->getMessage())->toContain('semantics version must be positive');
    }

    $badSemanticsName = $valid;
    $badSemanticsName['semantics']['name'] = '';
    expect(fn () => Witness::fromArray($badSemanticsName))
        ->toThrow(InvalidWitnessException::class, 'semantics name must not be empty');

    $badMetadata = $valid;
    $badMetadata['reproducibility']['generator'] = '';
    expect(fn () => Witness::fromArray($badMetadata))
        ->toThrow(InvalidWitnessException::class, 'must be a non-empty string');

    $badPropertyName = $valid;
    $badPropertyName['property']['name'] = '';
    expect(fn () => Witness::fromArray($badPropertyName))
        ->toThrow(InvalidWitnessException::class, 'Property identity name must not be empty');
});
