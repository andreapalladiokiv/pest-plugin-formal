<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

use Pest\Formal\Contract\ContractClause;
use Pest\Formal\Contract\MethodContract;
use Pest\Formal\Expression\SourceSpan;
use Pest\Formal\Verification\VerificationOutcomeStatus;

/**
 * @api
 */
final readonly class ContractEvidence
{
    /** @var list<string> */
    public readonly array $assumptions;

    /**
     * @param  array<array-key, string>  $assumptions
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public ContractEvidenceKind $kind,
        public VerificationOutcomeStatus $status,
        public MethodContract $contract,
        array $assumptions,
        public string $summary,
        public ?SourceSpan $failureLocation = null,
        public bool $experimental = false,
        public array $details = [],
    ) {
        $this->assumptions = array_values($assumptions);
    }

    public function isSuccessful(): bool
    {
        if ($this->experimental) {
            return false;
        }

        if ($this->kind === ContractEvidenceKind::SampledPhpCheck) {
            if ($this->status !== VerificationOutcomeStatus::Unknown) {
                return false;
            }

            $checked = $this->details['checkedSamples'] ?? 0;
            $failed = $this->details['failedSamples'] ?? 1;

            return is_int($checked) && $checked > 0 && $failed === 0;
        }

        return $this->status === VerificationOutcomeStatus::Proven;
    }

    public function hasFailure(): bool
    {
        return ! $this->isSuccessful();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'kindDescription' => $this->kind->describe(),
            'experimental' => $this->experimental,
            'status' => $this->status->value,
            'method' => $this->contract->target(),
            'source' => [
                'file' => $this->contract->source->file,
                'location' => $this->contract->source->span->describe(),
                'fingerprint' => $this->contract->source->fingerprint,
            ],
            'contract' => [
                'fingerprint' => $this->contract->fingerprint(),
                'sources' => array_map(static fn($source): string => $source->value, $this->contract->sources),
                'requires' => array_map(static fn(ContractClause $clause): string => $clause->format(), $this->contract->requires),
                'ensures' => array_map(static fn(ContractClause $clause): string => $clause->format(), $this->contract->ensures),
            ],
            'assumptions' => $this->assumptions,
            'failureLocation' => $this->failureLocation?->describe(),
            'summary' => $this->summary,
            'details' => $this->details,
        ];
    }

    public function describe(): string
    {
        $lines = [
            'Evidence: ' . $this->kind->value . ' - ' . $this->kind->describe(),
            'Status: ' . $this->status->value,
            'Experimental: ' . ($this->experimental ? 'yes (unvalidated translation; not proof evidence)' : 'no'),
            'Method: ' . $this->contract->target(),
            'Source: ' . $this->contract->source->span->format() . ' (method fingerprint ' . $this->contract->source->fingerprint . ')',
            'Contract: ' . $this->contract->fingerprint() . ' [' . ($this->contract->sources === [] ? 'model-only' : implode(', ', array_map(static fn($source): string => $source->value, $this->contract->sources))) . ']',
        ];

        if ($this->contract->requires === []) {
            $lines[] = '  Requires: (none)';
        } else {
            foreach ($this->contract->requires as $clause) {
                $lines[] = '  Requires: ' . $clause->format() . ' at ' . $clause->span->format();
            }
        }

        if ($this->contract->ensures === []) {
            $lines[] = '  Ensures: (none)';
        } else {
            foreach ($this->contract->ensures as $clause) {
                $lines[] = '  Ensures: ' . $clause->format() . ' at ' . $clause->span->format();
            }
        }

        $lines[] = 'Assumptions:';

        if ($this->assumptions === []) {
            $lines[] = '  - (none)';
        } else {
            foreach ($this->assumptions as $assumption) {
                $lines[] = '  - ' . $assumption;
            }
        }

        if ($this->failureLocation !== null) {
            $lines[] = 'Failure location: ' . $this->failureLocation->format();
        }

        foreach (['checkedSamples', 'passedSamples', 'failedSamples', 'skippedSamples'] as $counter) {
            if (array_key_exists($counter, $this->details)) {
                $lines[] = 'Samples: checked=' . ($this->details['checkedSamples'] ?? 0)
                    . ' passed=' . ($this->details['passedSamples'] ?? 0)
                    . ' failed=' . ($this->details['failedSamples'] ?? 0)
                    . ' skipped=' . ($this->details['skippedSamples'] ?? 0);

                break;
            }
        }

        if (array_key_exists('inputCount', $this->details)) {
            $lines[] = 'Inputs: ' . (string) $this->details['inputCount'];
        }

        if (array_key_exists('discardedSamples', $this->details)) {
            $lines[] = 'Discarded: ' . (string) $this->details['discardedSamples'];
        }

        if (isset($this->details['discarded']) && is_array($this->details['discarded'])) {
            foreach ($this->details['discarded'] as $discarded) {
                if (! is_array($discarded)) {
                    continue;
                }

                $arguments = $discarded['arguments'] ?? [];
                $argumentList = is_array($arguments)
                    ? implode(', ', array_map(static fn(mixed $value): string => (string) $value, $arguments))
                    : (string) $arguments;

                if (($discarded['kind'] ?? null) === 'construction') {
                    $lines[] = sprintf(
                        'Discarded input: %s; constructor/factory for %s refused: %s',
                        json_encode($discarded['assignments'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                        (string) ($discarded['call'] ?? 'value object'),
                        (string) ($discarded['error'] ?? 'construction failed'),
                    );

                    continue;
                }

                $lines[] = sprintf(
                    'Discarded input: %s; call %s(%s) violated Requires %s at %s',
                    json_encode($discarded['assignments'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    (string) ($discarded['call'] ?? ''),
                    $argumentList,
                    (string) ($discarded['violatedRequire'] ?? ''),
                    (string) ($discarded['requireLocation'] ?? ''),
                );
            }
        }

        if (array_key_exists('seed', $this->details)) {
            $lines[] = 'Seed: ' . (string) $this->details['seed'];
        }

        if (isset($this->details['notes']) && is_array($this->details['notes'])) {
            foreach ($this->details['notes'] as $note) {
                if (is_string($note) && $note !== '') {
                    $lines[] = 'Note: ' . $note;
                }
            }
        }

        if (isset($this->details['failure']) && is_array($this->details['failure'])) {
            $failure = $this->details['failure'];

            if (isset($failure['clauseLocation']) && is_string($failure['clauseLocation'])) {
                $lines[] = 'Failed condition location: ' . $failure['clauseLocation'];
            }

            if (isset($failure['calls']) && is_array($failure['calls']) && $failure['calls'] !== []) {
                $lines[] = 'Calls: ' . \Pest\Formal\Contract\ContractFailureDescription::calls($failure['calls']);
            }
        }

        if (isset($this->details['minimization']) && is_array($this->details['minimization'])
            && isset($this->details['minimization']['description'])
            && is_string($this->details['minimization']['description'])) {
            $lines[] = 'Minimization: ' . $this->details['minimization']['description'];
        }

        if (isset($this->details['sourceChange']) && is_string($this->details['sourceChange'])) {
            $lines[] = 'Source change: ' . $this->details['sourceChange'];
        }

        $lines[] = 'Message: ' . $this->summary;

        return implode("\n", $lines);
    }
}
