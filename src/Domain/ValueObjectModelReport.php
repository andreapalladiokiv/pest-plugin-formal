<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use Pest\Formal\Verification\VerificationResult;

/**
 * @api
 */
final readonly class ValueObjectModelReport
{
    /**
     * @param  array<string, VerificationResult>  $results
     */
    public function __construct(
        public ValueObjectMapping $mapping,
        public GeneratedValueObjectModel $generated,
        public array $results,
    ) {}

    public function isVerified(): bool
    {
        if ($this->results === []) {
            return false;
        }

        foreach ($this->results as $result) {
            if (! $result->isVerified()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, VerificationResult>
     */
    public function resultsByType(): array
    {
        $byType = [];

        foreach ($this->results as $declaration => $result) {
            if (preg_match('/\.([A-Za-z_][A-Za-z0-9_\']*)\.ext_eq$/', $declaration, $matches) === 1) {
                $type = $matches[1];

                if (str_starts_with($type, ValueObjectMapping::LEAN_TYPE_PREFIX)) {
                    $type = substr($type, strlen(ValueObjectMapping::LEAN_TYPE_PREFIX));
                }

                $byType[$type] = $result;
            }
        }

        return $byType;
    }

    public function describe(): string
    {
        $lines = [
            'Value object: ' . $this->mapping->class,
            'Lean root type: ' . $this->generated->rootType,
            'Model-only: explicit immutable field mapping (ADR 0001 no-go for automatic PHP source translation)',
            'Theorems:',
        ];

        foreach ($this->results as $declaration => $result) {
            $lines[] = "  - {$declaration}: {$result->status->value}";
        }

        return implode("\n", $lines);
    }
}
