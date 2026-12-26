<?php

declare(strict_types=1);

namespace Pest\Formal\Verification;

use InvalidArgumentException;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Witness\PropertyIdentity;
use Pest\Formal\Witness\Witness;

/**
 * @api
 */
final readonly class VerificationOutcome
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public VerificationOutcomeStatus $status,
        public ?PropertyIdentity $property = null,
        public ?Witness $witness = null,
        public string $message = '',
        public array $details = [],
    ) {
        if ($status === VerificationOutcomeStatus::Refuted && $witness === null) {
            throw new InvalidArgumentException('A refuted outcome requires a witness.');
        }

        if ($status !== VerificationOutcomeStatus::Refuted && $witness !== null) {
            throw new InvalidArgumentException('Only a refuted outcome may carry a witness.');
        }

        if ($witness !== null && $property !== null && ! $witness->property->equals($property)) {
            throw new InvalidArgumentException('Witness property identity does not match the outcome property.');
        }
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function proven(PropertySpecification|PropertyIdentity $property, string $message = '', array $details = []): self
    {
        return new self(VerificationOutcomeStatus::Proven, self::identity($property), message: $message, details: $details);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function refuted(PropertySpecification|PropertyIdentity $property, Witness $witness, string $message = '', array $details = []): self
    {
        if ($property instanceof PropertySpecification) {
            $witness->assertMatches($property);
        }

        return new self(
            VerificationOutcomeStatus::Refuted,
            self::identity($property),
            $witness,
            $message !== '' ? $message : 'Witness replayed as a violation of the declared semantics.',
            $details,
        );
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function unknown(PropertySpecification|PropertyIdentity|null $property, string $message = '', array $details = []): self
    {
        return new self(VerificationOutcomeStatus::Unknown, self::optionalIdentity($property), message: $message, details: $details);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function timeout(PropertySpecification|PropertyIdentity|null $property, string $message = '', array $details = []): self
    {
        return new self(VerificationOutcomeStatus::Timeout, self::optionalIdentity($property), message: $message, details: $details);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function unsupported(PropertySpecification|PropertyIdentity|null $property, string $message = '', array $details = []): self
    {
        return new self(VerificationOutcomeStatus::Unsupported, self::optionalIdentity($property), message: $message, details: $details);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function invalidSpecification(PropertySpecification|PropertyIdentity|null $property, string $message = '', array $details = []): self
    {
        return new self(VerificationOutcomeStatus::InvalidSpecification, self::optionalIdentity($property), message: $message, details: $details);
    }

    public static function fromVerificationResult(VerificationResult $result, ?PropertyIdentity $property = null): self
    {
        $status = VerificationOutcomeStatus::fromVerificationStatus($result->status);

        if ($status === VerificationOutcomeStatus::Proven && ! $result->isVerified()) {
            $status = VerificationOutcomeStatus::InvalidSpecification;
        }

        $message = $result->message ?? "Lean verifier returned {$result->status->value}.";

        if ($property === null && $result->expectedProposition === null && $result->declaration !== '') {
            // No property fingerprint is available from a theorem declaration;
            // callers that know the DSL property should pass its identity.
            $property = null;
        }

        return new self($status, $property, null, $message, [
            'verificationStatus' => $result->status->value,
            'declaration' => $result->declaration,
            'module' => $result->module,
        ]);
    }

    public function isProven(): bool
    {
        return $this->status === VerificationOutcomeStatus::Proven;
    }

    public function isRefuted(): bool
    {
        return $this->status === VerificationOutcomeStatus::Refuted;
    }

    public function hasWitness(): bool
    {
        return $this->witness !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'property' => $this->property?->toArray(),
            'witness' => $this->witness?->toArray(),
            'message' => $this->message,
            'details' => $this->details,
        ];
    }

    public function describe(): string
    {
        $lines = ['Status: ' . $this->status->value];

        if ($this->property !== null) {
            $lines[] = "Property: {$this->property->name} ({$this->property->fingerprint})";
        }

        if ($this->message !== '') {
            $lines[] = 'Message: ' . $this->message;
        }

        if ($this->witness !== null) {
            $lines[] = 'Assignments: ' . json_encode($this->witness->values(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        return implode("\n", $lines);
    }

    private static function identity(PropertySpecification|PropertyIdentity $property): PropertyIdentity
    {
        return $property instanceof PropertySpecification ? PropertyIdentity::fromSpecification($property) : $property;
    }

    private static function optionalIdentity(PropertySpecification|PropertyIdentity|null $property): ?PropertyIdentity
    {
        return $property === null ? null : self::identity($property);
    }
}
