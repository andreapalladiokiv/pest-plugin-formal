<?php

declare(strict_types=1);

namespace Pest\Formal\Cache;

use Closure;
use Pest\Formal\Lean\DeclarationInspection;
use Pest\Formal\Lean\DeclarationKind;
use Pest\Formal\Lean\Diagnostic;
use Pest\Formal\Lean\DiagnosticSeverity;
use Pest\Formal\Lean\SourceLocation;
use Pest\Formal\Verification\VerificationResult;
use Pest\Formal\Verification\VerificationStatus;

/**
 * Serializes verified proof results into the content-addressed cache. Only
 * deterministic, complete results are stored; timeouts, missing toolchains and
 * process failures are always recomputed.
 *
 * @internal
 */
final class ProofVerificationCache
{
    private const string NAMESPACE = 'lean-proof';

    private const int PAYLOAD_VERSION = 1;

    public function __construct(private readonly ArtifactCache $cache) {}

    /**
     * @param  Closure(): VerificationResult  $compute
     * @param  (Closure(VerificationResult): bool)|null  $accept
     * @return array{result: VerificationResult, hit: bool, key: string}
     */
    public function remember(string $key, Closure $compute, ?Closure $accept = null): array
    {
        $computed = null;
        $accepts = static fn (VerificationResult $result): bool => $accept === null || $accept($result);

        $entry = $this->cache->remember(
            self::NAMESPACE,
            $key,
            function () use ($compute, &$computed, $accepts): ?array {
                $computed = $compute();

                if (! self::isCacheable($computed) || ! $accepts($computed)) {
                    return null;
                }

                return [
                    'payloadVersion' => self::PAYLOAD_VERSION,
                    'result' => self::encodeResult($computed),
                ];
            },
            static function (array $payload) use ($accepts): bool {
                if (($payload['payloadVersion'] ?? null) !== self::PAYLOAD_VERSION
                    || ! is_array($payload['result'] ?? null)) {
                    return false;
                }

                $decoded = self::decodeResult($payload['result']);

                return $decoded !== null && self::isCacheable($decoded) && $accepts($decoded);
            },
        );

        if ($entry['hit']) {
            $decoded = is_array($entry['payload']['result'] ?? null)
                ? self::decodeResult($entry['payload']['result'])
                : null;

            if ($decoded === null || ! self::isCacheable($decoded) || ! $accepts($decoded)) {
                // The validator should have rejected a malformed or mismatched
                // payload; fall back to direct computation rather than trusting it.
                $result = $compute();

                return ['result' => $result->withCacheMetadata($key, false), 'hit' => false, 'key' => $key];
            }

            return ['result' => $decoded->withCacheMetadata($key, true), 'hit' => true, 'key' => $key];
        }

        $result = $computed;

        if (! $result instanceof VerificationResult) {
            $result = $compute();
        }

        $cacheable = self::isCacheable($result);

        return [
            'result' => $cacheable ? $result->withCacheMetadata($key, false) : $result,
            'hit' => false,
            'key' => $key,
        ];
    }

    public static function isCacheable(VerificationResult $result): bool
    {
        return match ($result->status) {
            VerificationStatus::Verified => $result->isVerified(),
            VerificationStatus::ElaborationFailed,
            VerificationStatus::ProofFailed => self::hasLeanErrorDiagnostic($result),
            VerificationStatus::DeclarationNotFound,
            VerificationStatus::NotATheorem,
            VerificationStatus::InvalidStatement,
            VerificationStatus::StatementMismatch,
            VerificationStatus::DisallowedAxiom,
            VerificationStatus::ContradictoryAssumptions => true,
            VerificationStatus::MissingToolchain,
            VerificationStatus::Timeout,
            VerificationStatus::ProcessFailure,
            VerificationStatus::SatisfiabilityUnknown => false,
        };
    }

    private static function hasLeanErrorDiagnostic(VerificationResult $result): bool
    {
        foreach ($result->diagnostics as $diagnostic) {
            if ($diagnostic->severity === DiagnosticSeverity::Error && trim($diagnostic->message) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public static function encodeResult(VerificationResult $result): array
    {
        return [
            'status' => $result->status->value,
            'module' => $result->module,
            'declaration' => $result->declaration,
            'expectedProposition' => $result->expectedProposition,
            'inspection' => $result->inspection === null ? null : [
                'name' => $result->inspection->name,
                'kind' => $result->inspection->kind->value,
                'proposition' => $result->inspection->proposition,
                'axioms' => $result->inspection->axioms,
                'statementMatches' => $result->inspection->statementMatches,
                'expectedError' => $result->inspection->expectedError,
            ],
            'diagnostics' => array_map(static fn (Diagnostic $diagnostic): array => [
                'severity' => $diagnostic->severity->value,
                'location' => [
                    'file' => $diagnostic->location->file,
                    'line' => $diagnostic->location->line,
                    'column' => $diagnostic->location->column,
                ],
                'message' => $diagnostic->message,
                'raw' => $diagnostic->raw,
            ], $result->diagnostics),
            'disallowedAxioms' => $result->disallowedAxioms,
            'message' => $result->message,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function decodeResult(array $data): ?VerificationResult
    {
        $status = is_string($data['status'] ?? null) ? VerificationStatus::tryFrom($data['status']) : null;
        $module = $data['module'] ?? null;
        $declaration = $data['declaration'] ?? null;
        $expectedProposition = $data['expectedProposition'] ?? null;
        $message = $data['message'] ?? null;
        $disallowedAxioms = $data['disallowedAxioms'] ?? [];
        $diagnosticsData = $data['diagnostics'] ?? [];
        $inspectionData = $data['inspection'] ?? null;

        if ($status === null || ! is_string($module) || ! is_string($declaration)) {
            return null;
        }

        if ($expectedProposition !== null && ! is_string($expectedProposition)) {
            return null;
        }

        if ($message !== null && ! is_string($message)) {
            return null;
        }

        if (! is_array($disallowedAxioms) || ! is_array($diagnosticsData)) {
            return null;
        }

        $disallowed = [];

        foreach ($disallowedAxioms as $axiom) {
            if (! is_string($axiom)) {
                return null;
            }

            $disallowed[] = $axiom;
        }

        $diagnostics = [];

        foreach ($diagnosticsData as $diagnosticData) {
            if (! is_array($diagnosticData)) {
                return null;
            }

            $severity = is_string($diagnosticData['severity'] ?? null)
                ? DiagnosticSeverity::tryFrom($diagnosticData['severity'])
                : null;
            $locationData = $diagnosticData['location'] ?? null;
            $diagnosticMessage = $diagnosticData['message'] ?? null;
            $raw = $diagnosticData['raw'] ?? null;

            if ($severity === null || ! is_array($locationData)
                || ! is_string($locationData['file'] ?? null)
                || ! is_int($locationData['line'] ?? null)
                || ! is_int($locationData['column'] ?? null)
                || ! is_string($diagnosticMessage) || ! is_string($raw)) {
                return null;
            }

            $diagnostics[] = new Diagnostic(
                $severity,
                new SourceLocation($locationData['file'], $locationData['line'], $locationData['column']),
                $diagnosticMessage,
                $raw,
            );
        }

        $inspection = null;

        if ($inspectionData !== null) {
            if (! is_array($inspectionData)
                || ! is_string($inspectionData['name'] ?? null)
                || ! is_string($inspectionData['kind'] ?? null)
                || ! is_string($inspectionData['proposition'] ?? null)
                || ! is_array($inspectionData['axioms'] ?? null)
                || ! (is_bool($inspectionData['statementMatches'] ?? null) || ($inspectionData['statementMatches'] ?? null) === null)
                || ! (is_string($inspectionData['expectedError'] ?? null) || ($inspectionData['expectedError'] ?? null) === null)) {
                return null;
            }

            $kind = DeclarationKind::tryFrom($inspectionData['kind']);

            if ($kind === null) {
                return null;
            }

            $axioms = [];

            foreach ($inspectionData['axioms'] as $axiom) {
                if (! is_string($axiom)) {
                    return null;
                }

                $axioms[] = $axiom;
            }

            $inspection = new DeclarationInspection(
                name: $inspectionData['name'],
                kind: $kind,
                proposition: $inspectionData['proposition'],
                axioms: $axioms,
                statementMatches: $inspectionData['statementMatches'],
                expectedError: $inspectionData['expectedError'],
            );
        }

        $result = new VerificationResult(
            status: $status,
            module: $module,
            declaration: $declaration,
            expectedProposition: $expectedProposition,
            inspection: $inspection,
            diagnostics: $diagnostics,
            disallowedAxioms: $disallowed,
            message: $message,
        );

        if ($status === VerificationStatus::Verified && ! $result->isVerified()) {
            return null;
        }

        return $result;
    }
}
