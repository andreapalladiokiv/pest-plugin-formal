<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

use Pest\Formal\Verification\VerificationOutcomeStatus;
use Pest\Formal\Verification\VerificationResult;
use Pest\Formal\Verification\VerificationStatus;

/**
 * One check entry in a versioned verification report. It carries the evidence
 * kind, source locations, diagnostics, replay hint and machine-readable
 * details without collapsing different evidence classes into one verdict.
 *
 * @api
 */
final readonly class ReportCheck
{
    /** @var list<ReportLocation> */
    public readonly array $locations;

    /** @var list<ReportDiagnostic> */
    public readonly array $diagnostics;

    /**
     * @param  array<array-key, ReportLocation>  $locations
     * @param  array<array-key, ReportDiagnostic>  $diagnostics
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public string $id,
        public string $name,
        public bool $required,
        public string $status,
        public ReportEvidenceKind $evidenceKind,
        public bool $passed,
        array $locations = [],
        array $diagnostics = [],
        public ?ReplayHint $replay = null,
        public ?string $message = null,
        public array $details = [],
    ) {
        $this->locations = array_values($locations);
        $this->diagnostics = array_values($diagnostics);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function fromVerificationResult(
        VerificationResult $result,
        string $id,
        string $name,
        bool $required,
        ?ReportEvidenceKind $evidenceKind = null,
        ?ReplayHint $replay = null,
        array $details = [],
    ): self {
        $locations = [];
        $diagnostics = [];
        $seenLocations = [];

        foreach ($result->diagnostics as $diagnostic) {
            $reportDiagnostic = ReportDiagnostic::fromLeanDiagnostic($diagnostic);
            $diagnostics[] = $reportDiagnostic;
            $key = $reportDiagnostic->location->format();

            if (! isset($seenLocations[$key])) {
                $seenLocations[$key] = true;
                $locations[] = $reportDiagnostic->location;
            }
        }

        $mergedDetails = [
            ...$details,
            'module' => $result->module,
            'declaration' => $result->declaration,
            'expectedProposition' => $result->expectedProposition,
            'cacheKey' => $result->cacheKey,
            'cacheHit' => $result->isCacheHit(),
        ];

        if ($result->inspection !== null) {
            $mergedDetails['inspection'] = [
                'name' => $result->inspection->name,
                'kind' => $result->inspection->kind->value,
                'proposition' => $result->inspection->proposition,
                'axioms' => $result->inspection->axioms,
                'statementMatches' => $result->inspection->statementMatches,
                'expectedError' => $result->inspection->expectedError,
            ];
        }

        if ($result->disallowedAxioms !== []) {
            $mergedDetails['disallowedAxioms'] = $result->disallowedAxioms;
        }

        return new self(
            id: $id,
            name: $name,
            required: $required,
            status: $result->status->value,
            evidenceKind: $evidenceKind ?? ReportEvidenceKind::LeanProof,
            passed: $result->isVerified(),
            locations: $locations,
            diagnostics: $diagnostics,
            replay: $replay,
            message: $result->message ?? $result->describe(),
            details: $mergedDetails,
        );
    }

    public static function fromContractEvidence(
        ContractEvidence $evidence,
        string $id,
        string $name,
        bool $required,
        ?ReplayHint $replay = null,
    ): self {
        $locations = [ReportLocation::fromSpan($evidence->contract->source->span)];
        $seen = [$locations[0]->format() => true];

        if ($evidence->failureLocation !== null) {
            $failure = ReportLocation::fromSpan($evidence->failureLocation);

            if (! isset($seen[$failure->format()])) {
                $locations[] = $failure;
            }
        }

        return new self(
            id: $id,
            name: $name,
            required: $required,
            status: $evidence->status->value,
            evidenceKind: ReportEvidenceKind::fromContractEvidenceKind($evidence->kind),
            passed: $evidence->isSuccessful(),
            locations: $locations,
            diagnostics: [],
            replay: $replay,
            message: $evidence->summary,
            details: [
                'experimental' => $evidence->experimental,
                'method' => $evidence->contract->target(),
                'contractFingerprint' => $evidence->contract->fingerprint(),
                'evidenceKindDescription' => $evidence->kind->describe(),
                'assumptions' => $evidence->assumptions,
                'evidence' => $evidence->toArray(),
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'required' => $this->required,
            'status' => $this->status,
            'passed' => $this->passed,
            'evidenceKind' => $this->evidenceKind->value,
            'evidenceKindDescription' => $this->evidenceKind->describe(),
            'locations' => array_map(static fn(ReportLocation $location): array => $location->toArray(), $this->locations),
            'diagnostics' => array_map(static fn(ReportDiagnostic $diagnostic): array => $diagnostic->toArray(), $this->diagnostics),
            'replay' => $this->replay?->toArray(),
            'message' => $this->message,
            'details' => $this->details,
        ];
    }

    public function describe(): string
    {
        $lines = [
            sprintf(
                '%s %s (%s, %s) [%s]',
                $this->passed ? 'PASS' : 'FAIL',
                $this->name,
                $this->required ? 'required' : 'optional',
                $this->status,
                $this->evidenceKind->value,
            ),
        ];

        if ($this->message !== null && $this->message !== '') {
            $messageLines = preg_split('/\R/', $this->message);

            if ($messageLines === false) {
                $messageLines = [];
            }

            foreach ($messageLines as $line) {
                $lines[] = '  ' . $line;
            }
        }

        foreach ($this->locations as $location) {
            $lines[] = '  location: ' . $location->format();
        }

        foreach ($this->diagnostics as $diagnostic) {
            $lines[] = '  diagnostic: ' . $diagnostic->format();
        }

        if ($this->replay !== null) {
            $lines[] = '  replay: ' . $this->replay->command;

            if ($this->replay->hint !== null) {
                $lines[] = '  replay hint: ' . $this->replay->hint;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $id = $data['id'] ?? null;
        $name = $data['name'] ?? null;
        $required = $data['required'] ?? null;
        $status = $data['status'] ?? null;
        $evidenceKindValue = $data['evidenceKind'] ?? null;
        $passed = $data['passed'] ?? null;
        $message = $data['message'] ?? null;

        if (! is_string($id) || ! is_string($name) || ! is_bool($required)
            || ! is_string($status) || ! is_string($evidenceKindValue) || ! is_bool($passed)
            || ($message !== null && ! is_string($message))) {
            return null;
        }

        $evidenceKind = ReportEvidenceKind::tryFrom($evidenceKindValue);

        if ($evidenceKind === null) {
            return null;
        }

        $locationsData = $data['locations'] ?? [];
        $diagnosticsData = $data['diagnostics'] ?? [];
        $details = $data['details'] ?? [];

        if (! is_array($locationsData) || ! is_array($diagnosticsData) || ! is_array($details)) {
            return null;
        }

        $locations = [];

        foreach ($locationsData as $locationData) {
            if (! is_array($locationData)) {
                return null;
            }

            $location = ReportLocation::fromArray($locationData);

            if ($location === null) {
                return null;
            }

            $locations[] = $location;
        }

        $diagnostics = [];

        foreach ($diagnosticsData as $diagnosticData) {
            if (! is_array($diagnosticData)) {
                return null;
            }

            $diagnostic = ReportDiagnostic::fromArray($diagnosticData);

            if ($diagnostic === null) {
                return null;
            }

            $diagnostics[] = $diagnostic;
        }

        $replayData = $data['replay'] ?? null;
        $replay = null;

        if ($replayData !== null) {
            if (! is_array($replayData)) {
                return null;
            }

            $replay = ReplayHint::fromArray($replayData);

            if ($replay === null) {
                return null;
            }
        }

        if (! self::isStatusConsistent($evidenceKind, $status, $passed, $details)) {
            return null;
        }

        return new self(
            id: $id,
            name: $name,
            required: $required,
            status: $status,
            evidenceKind: $evidenceKind,
            passed: $passed,
            locations: $locations,
            diagnostics: $diagnostics,
            replay: $replay,
            message: $message,
            details: $details,
        );
    }

    /**
     * Rejects parsed checks whose pass/fail flag contradicts their status,
     * evidence kind or recorded evidence details.
     *
     * @param  array<string, mixed>  $details
     */
    private static function isStatusConsistent(
        ReportEvidenceKind $evidenceKind,
        string $status,
        bool $passed,
        array $details,
    ): bool {
        if (! in_array($status, self::allowedStatuses($evidenceKind), true)) {
            return false;
        }

        if (array_key_exists('experimental', $details) && ! is_bool($details['experimental'])) {
            return false;
        }

        $experimental = ($details['experimental'] ?? false) === true;

        if ($experimental) {
            return $passed === false;
        }

        $isProofVerdict = in_array($status, [
            VerificationStatus::Verified->value,
            VerificationOutcomeStatus::Proven->value,
        ], true);

        if ($evidenceKind === ReportEvidenceKind::SampledPhpCheck) {
            return self::sampledCheckConsistent($status, $passed, $details);
        }

        if ($isProofVerdict) {
            return $passed === true;
        }

        return $passed === false;
    }

    /**
     * @return list<string>
     */
    private static function allowedStatuses(ReportEvidenceKind $evidenceKind): array
    {
        $verification = array_map(
            static fn(VerificationStatus $status): string => $status->value,
            VerificationStatus::cases(),
        );
        $outcome = array_map(
            static fn(VerificationOutcomeStatus $status): string => $status->value,
            VerificationOutcomeStatus::cases(),
        );
        $nonProofOutcome = array_values(array_filter(
            $outcome,
            static fn(string $status): bool => $status !== VerificationOutcomeStatus::Proven->value,
        ));

        return match ($evidenceKind) {
            ReportEvidenceKind::LeanProof => $verification,
            ReportEvidenceKind::ModelProof => array_values(array_unique([...$verification, ...$outcome])),
            ReportEvidenceKind::TranslatedObligation => $outcome,
            ReportEvidenceKind::SampledPhpCheck,
            ReportEvidenceKind::Counterexample,
            ReportEvidenceKind::Conformance,
            ReportEvidenceKind::DomainContract => $nonProofOutcome,
        };
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private static function sampledCheckConsistent(string $status, bool $passed, array $details): bool
    {
        $counters = self::sampledCounters($details);

        if ($counters === false) {
            return false;
        }

        if ($status === VerificationOutcomeStatus::Unknown->value) {
            if ($counters === null) {
                return $passed === false;
            }

            $expectedPassed = $counters['checkedSamples'] > 0
                && $counters['failedSamples'] === 0
                && $counters['passedSamples'] === $counters['checkedSamples'];

            return $passed === $expectedPassed;
        }

        if ($status === VerificationOutcomeStatus::Refuted->value) {
            if ($passed) {
                return false;
            }

            if ($counters === null) {
                return true;
            }

            return $counters['checkedSamples'] > 0 && $counters['failedSamples'] > 0;
        }

        return $passed === false;
    }

    /**
     * Returns null when no sample counters are present, false when counters are
     * malformed and the normalized counters otherwise.
     *
     * @param  array<string, mixed>  $details
     * @return array{checkedSamples: int, passedSamples: int, failedSamples: int, skippedSamples: int}|false|null
     */
    private static function sampledCounters(array $details): array|false|null
    {
        if (! array_key_exists('evidence', $details)) {
            return null;
        }

        $evidence = $details['evidence'];

        if (! is_array($evidence)) {
            return false;
        }

        $evidenceDetails = $evidence['details'] ?? null;

        if ($evidenceDetails === null) {
            return null;
        }

        if (! is_array($evidenceDetails)) {
            return false;
        }

        $keys = ['checkedSamples', 'passedSamples', 'failedSamples', 'skippedSamples'];
        $present = false;

        foreach ($keys as $key) {
            if (array_key_exists($key, $evidenceDetails)) {
                $present = true;

                break;
            }
        }

        if (! $present) {
            return null;
        }

        $counters = [];

        foreach ($keys as $key) {
            $value = $evidenceDetails[$key] ?? null;

            if (! is_int($value) || $value < 0) {
                return false;
            }

            $counters[$key] = $value;
        }

        if ($counters['passedSamples'] + $counters['failedSamples'] !== $counters['checkedSamples']) {
            return false;
        }

        return [
            'checkedSamples' => $counters['checkedSamples'],
            'passedSamples' => $counters['passedSamples'],
            'failedSamples' => $counters['failedSamples'],
            'skippedSamples' => $counters['skippedSamples'],
        ];
    }
}
