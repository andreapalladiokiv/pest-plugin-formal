#!/usr/bin/env php
<?php

declare(strict_types=1);

use Pest\Formal\Cache\ArtifactCache;
use Pest\Formal\Cache\ProofInputFingerprint;
use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Lean\DeclarationInspection;
use Pest\Formal\Lean\DeclarationKind;
use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Lean\LeanRunner;
use Pest\Formal\Property\PropertyVerifier;
use Pest\Formal\Report\ContractEvidenceReporter;
use Pest\Formal\Report\VerificationReportRunner;
use Pest\Formal\Verification\AxiomPolicy;
use Pest\Formal\Verification\TheoremVerifier;
use Pest\Formal\Verification\VerificationOutcomeStatus;
use Pest\Formal\Verification\VerificationResult;
use Pest\Formal\Verification\VerificationStatus;

$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';
require_once __DIR__ . '/Properties.php';

use function PestFormalFixture\ProofAudit\unsupportedBooleanNegation;
use function PestFormalFixture\ProofAudit\unsupportedFunctionCall;
use function PestFormalFixture\ProofAudit\unsupportedLooseComparison;
use function PestFormalFixture\ProofAudit\unsupportedMultiplication;
use function PestFormalFixture\ProofAudit\vacuousBooleanFalse;
use function PestFormalFixture\ProofAudit\vacuousEqualityContradiction;
use function PestFormalFixture\ProofAudit\vacuousIntegerContradiction;

function auditFail(string $message): never
{
    fwrite(STDERR, "Proof audit failed: {$message}\n");
    exit(1);
}

function auditCheck(bool $condition, string $message): void
{
    if (! $condition) {
        auditFail($message);
    }
}

function auditRemove(string $directory): void
{
    if (! is_dir($directory)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($directory);
}

function auditCopy(string $source, string $destination): void
{
    if (! is_dir($destination) && ! mkdir($destination, 0o777, true) && ! is_dir($destination)) {
        throw new RuntimeException("Unable to create {$destination}");
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );

    foreach ($items as $item) {
        $relative = substr($item->getPathname(), strlen($source) + 1);
        $target = $destination . '/' . $relative;

        if ($item->isDir()) {
            if (! is_dir($target)) {
                mkdir($target, 0o777, true);
            }
        } else {
            if (! is_dir(dirname($target)) && ! mkdir(dirname($target), 0o777, true) && ! is_dir(dirname($target))) {
                throw new RuntimeException('Unable to create ' . dirname($target));
            }

            copy($item->getPathname(), $target);
        }
    }
}

$work = dirname(__DIR__, 2) . '/build/proof-audit';
auditRemove($work);
mkdir($work, 0o777, true);
$projectDirectory = $work . '/project';
auditCopy(__DIR__ . '/lean', $projectDirectory);
$project = new LeanProject($projectDirectory, 'Audit', timeoutSeconds: 120.0);
$verifier = new TheoremVerifier();

$vacuousCases = [
    'integer contradiction' => [vacuousIntegerContradiction(), VerificationStatus::ContradictoryAssumptions],
    'equality contradiction' => [vacuousEqualityContradiction(), VerificationStatus::ContradictoryAssumptions],
    'boolean false' => [vacuousBooleanFalse(), VerificationStatus::ContradictoryAssumptions],
];

foreach ($vacuousCases as $name => [$property, $expectedStatus]) {
    $result = (new PropertyVerifier($verifier))->verify(
        $property,
        temporaryBaseDirectory: $work . '/properties/' . str_replace(' ', '-', $name),
    );
    auditCheck(! $result->isVerified(), "vacuous assumption {$name} was reported verified");
    auditCheck($result->status === $expectedStatus, "vacuous assumption {$name} returned {$result->status->value}");
}

$mismatch = $verifier->verify($project, 'Audit.cap', '2 + 2 = 5', cacheEnabled: false);
auditCheck($mismatch->status === VerificationStatus::StatementMismatch, 'mismatched proposition was not rejected');
auditCheck(! $mismatch->isVerified(), 'mismatched proposition verified');

$missing = $verifier->verify($project, 'Audit.doesNotExist', '2 + 2 = 4', cacheEnabled: false);
auditCheck($missing->status === VerificationStatus::DeclarationNotFound, 'mismatched declaration was not rejected');

$axiom = $verifier->verify($project, 'Audit.usesUntrusted', '2 + 2 = 4', cacheEnabled: false);
auditCheck($axiom->status === VerificationStatus::DisallowedAxiom, 'custom axiom was not rejected');
auditCheck(! $axiom->isVerified(), 'custom axiom verified');

$sorry = $verifier->verify($project, 'Audit.unfinished', '1 + 1 = 2', cacheEnabled: false);
auditCheck($sorry->status === VerificationStatus::DisallowedAxiom, 'sorry proof was not rejected');

foreach ([
    'multiplication' => unsupportedMultiplication(...),
    'boolean negation' => unsupportedBooleanNegation(...),
    'function call' => unsupportedFunctionCall(...),
    'loose comparison' => unsupportedLooseComparison(...),
] as $name => $factory) {
    try {
        $factory();
        auditFail("unsupported syntax ({$name}) did not throw");
    } catch (ParseException $exception) {
        auditCheck($exception->span !== null, "unsupported syntax ({$name}) had no source span");
    }
}

$runner = new VerificationReportRunner(cacheEnabled: false);
$check = new \Pest\Formal\Report\CheckDefinition(
    id: 'unsupported',
    name: 'unsupported syntax',
    required: true,
    kind: \Pest\Formal\Report\CheckKind::Property,
    specPath: __DIR__ . '/unsupported-property.php',
);
$unsupportedReport = $runner->runCheck($check);
auditCheck($unsupportedReport->status === 'invalid_specification', "unsupported syntax report status {$unsupportedReport->status}");
auditCheck(! $unsupportedReport->passed, 'unsupported syntax report passed');

$malformed = new VerificationResult(
    status: VerificationStatus::Verified,
    module: 'Formal',
    declaration: 'Formal.fake',
    expectedProposition: 'True',
    inspection: new DeclarationInspection(
        name: 'Formal.other',
        kind: DeclarationKind::Theorem,
        proposition: 'True',
        axioms: [],
        statementMatches: true,
    ),
);
auditCheck(! $malformed->isVerified(), 'mismatched inspection declaration was accepted');
auditCheck(
    VerificationOutcomeStatus::fromVerificationStatus($malformed->status) !== VerificationOutcomeStatus::Proven
        || ! $malformed->isVerified(),
    'malformed verification result remained proven',
);

$contractFile = $work . '/Contract.php';
file_put_contents($contractFile, <<<'PHP'
<?php
declare(strict_types=1);
namespace PestFormalFixture\ProofAudit;
final class Contract
{
    public function id(int $x): int
    {
        return $x;
    }
}
PHP);
require_once $contractFile;
$contract = (new MethodContractDiscovery())->discover(\PestFormalFixture\ProofAudit\Contract::class, 'id');
$property = vacuousIntegerContradiction();
$evidence = (new ContractEvidenceReporter())->modelProof($contract, $property, $malformed);
auditCheck(! $evidence->isSuccessful(), 'malformed verification result produced successful contract evidence');
auditCheck($evidence->status !== VerificationOutcomeStatus::Proven, 'malformed verification result was reported proven');

$cacheDirectory = $work . '/cache';
$binaries = (new LeanRunner())->resolveToolchainPaths($project);
auditCheck($binaries !== null, 'Lean toolchain binaries were not resolved');
$policy = AxiomPolicy::standard();
$capKey = ProofInputFingerprint::compute($project, 'Audit.cap', '2 + 2 = 4', 120.0, $policy, $binaries)->fingerprint;
$otherKey = ProofInputFingerprint::compute($project, 'Audit.other', '1 + 1 = 2', 120.0, $policy, $binaries)->fingerprint;
auditCheck(is_string($capKey) && is_string($otherKey), 'cache keys could not be computed');
$cap = $verifier->verify($project, 'Audit.cap', '2 + 2 = 4', cacheDirectory: $cacheDirectory);
auditCheck($cap->status === VerificationStatus::Verified && $cap->isVerified(), 'cache warm-up failed');
$cache = new ArtifactCache($cacheDirectory);
$capArtifact = $cache->artifactPath('lean-proof', $capKey);
$otherArtifact = $cache->artifactPath('lean-proof', $otherKey);
if (! is_dir(dirname($otherArtifact))) {
    mkdir(dirname($otherArtifact), 0o777, true);
}
copy($capArtifact, $otherArtifact);
$other = $verifier->verify($project, 'Audit.other', '1 + 1 = 2', cacheDirectory: $cacheDirectory);
auditCheck($other->status === VerificationStatus::Verified, 'copied stale cache artifact blocked valid recomputation');
auditCheck($other->declaration === 'Audit.other', 'stale cache artifact was served for another declaration');
auditCheck($other->cacheKey === $otherKey, 'other declaration used the wrong cache key');

$leanFile = $projectDirectory . '/lean/Audit.lean';
file_put_contents(
    $leanFile,
    str_replace("theorem other : 1 + 1 = 2 := by\n  omega", "theorem other : 1 + 1 = 2 := by\n  sorry", (string) file_get_contents($leanFile)),
);
$stale = $verifier->verify($project, 'Audit.other', '1 + 1 = 2', cacheDirectory: $cacheDirectory);
auditCheck($stale->status === VerificationStatus::DisallowedAxiom, 'changed source reused stale cache artifact');
auditCheck(! $stale->isVerified(), 'stale cache artifact verified after source change');

echo "Proof audit adversarial fixtures passed: vacuous assumptions, mismatched declarations, stale artifacts and unsupported syntax fail closed.\n";
