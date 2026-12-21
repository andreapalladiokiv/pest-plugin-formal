<?php

declare(strict_types=1);

namespace Pest\Formal\SelfVerification;

use InvalidArgumentException;

/**
 * One input/output sample for the reporting policy model.
  * @api
 */
final readonly class SelfVerificationReportingSample
{
    /**
     * @param  array{declaration: string, proposition: string, allowedAxioms: list<string>}  $request
     * @param  array{declaration: string, proposition: string, propertyDeclaration: string, propertyProposition: string, status: string, fresh: bool, axioms: list<string>, searchOutcome: string}  $evidence
     */
    public function __construct(
        public string $name,
        public array $request,
        public array $evidence,
        public string $expectedStatus,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Self-verification reporting sample name must not be empty.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['name', 'request', 'evidence', 'expectedStatus'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidArgumentException("Missing self-verification reporting sample field: {$key}.");
            }
        }

        if (! is_string($data['name']) || ! is_array($data['request'])
            || ! is_array($data['evidence']) || ! is_string($data['expectedStatus'])) {
            throw new InvalidArgumentException('Malformed self-verification reporting sample.');
        }

        $request = self::parseRequest($data['request']);
        $evidence = self::parseEvidence($data['evidence']);

        return new self($data['name'], $request, $evidence, $data['expectedStatus']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{declaration: string, proposition: string, allowedAxioms: list<string>}
     */
    private static function parseRequest(array $data): array
    {
        foreach (['declaration', 'proposition', 'allowedAxioms'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidArgumentException("Missing self-verification report request field: {$key}.");
            }
        }

        if (! is_string($data['declaration']) || ! is_string($data['proposition']) || ! is_array($data['allowedAxioms'])) {
            throw new InvalidArgumentException('Malformed self-verification report request.');
        }

        $allowed = [];

        foreach ($data['allowedAxioms'] as $axiom) {
            if (! is_string($axiom)) {
                throw new InvalidArgumentException('Report request allowedAxioms must be strings.');
            }

            $allowed[] = $axiom;
        }

        return [
            'declaration' => $data['declaration'],
            'proposition' => $data['proposition'],
            'allowedAxioms' => $allowed,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{declaration: string, proposition: string, propertyDeclaration: string, propertyProposition: string, status: string, fresh: bool, axioms: list<string>, searchOutcome: string}
     */
    private static function parseEvidence(array $data): array
    {
        foreach (['declaration', 'proposition', 'status', 'fresh', 'axioms'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidArgumentException("Missing self-verification report evidence field: {$key}.");
            }
        }

        if (! is_string($data['declaration']) || ! is_string($data['proposition'])
            || ! is_string($data['status']) || ! is_bool($data['fresh']) || ! is_array($data['axioms'])) {
            throw new InvalidArgumentException('Malformed self-verification report evidence.');
        }

        if (! in_array($data['status'], ['complete', 'incomplete', 'timeout', 'search_only'], true)) {
            throw new InvalidArgumentException("Unsupported self-verification evidence status: {$data['status']}");
        }

        $propertyDeclaration = $data['propertyDeclaration'] ?? $data['declaration'];
        $propertyProposition = $data['propertyProposition'] ?? $data['proposition'];
        $searchOutcome = $data['searchOutcome'] ?? 'unknown';

        if (! is_string($propertyDeclaration) || ! is_string($propertyProposition)) {
            throw new InvalidArgumentException('Self-verification evidence property identity must be strings.');
        }

        if (! is_string($searchOutcome)
            || ! in_array($searchOutcome, ['unknown', 'refuted', 'timeout', 'invalid_specification'], true)) {
            throw new InvalidArgumentException('Unsupported self-verification search outcome.');
        }

        $axioms = [];

        foreach ($data['axioms'] as $axiom) {
            if (! is_string($axiom)) {
                throw new InvalidArgumentException('Report evidence axioms must be strings.');
            }

            $axioms[] = $axiom;
        }

        return [
            'declaration' => $data['declaration'],
            'proposition' => $data['proposition'],
            'propertyDeclaration' => $propertyDeclaration,
            'propertyProposition' => $propertyProposition,
            'status' => $data['status'],
            'fresh' => $data['fresh'],
            'axioms' => $axioms,
            'searchOutcome' => $searchOutcome,
        ];
    }
}
