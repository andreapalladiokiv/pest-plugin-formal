<?php

declare(strict_types=1);

use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Verification\TheoremVerifier;

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

if ($argc < 5) {
    fwrite(STDERR, "Usage: worker.php <project> <cacheDir> <declaration> <expected>\n");
    exit(2);
}

$project = $argv[1];
$cacheDirectory = $argv[2];
$declaration = $argv[3];
$expected = $argv[4] === '' ? null : $argv[4];

$fakeLean = getenv('PEST_FORMAL_FAKE_LEAN');
$fakeLake = getenv('PEST_FORMAL_FAKE_LAKE');

if (! is_string($fakeLean) || ! is_string($fakeLake)) {
    fwrite(STDERR, "PEST_FORMAL_FAKE_LEAN and PEST_FORMAL_FAKE_LAKE are required.\n");
    exit(2);
}

$result = (new TheoremVerifier())->verify(
    project: new LeanProject(
        directory: $project,
        module: 'CacheRoot',
        leanBinary: $fakeLean,
        lakeBinary: $fakeLake,
        timeoutSeconds: 20.0,
    ),
    declaration: $declaration,
    expectedProposition: $expected,
    cacheDirectory: $cacheDirectory,
);

echo json_encode([
    'status' => $result->status->value,
    'cacheHit' => $result->isCacheHit(),
    'cacheKey' => $result->cacheKey,
    'message' => $result->message,
    'expectedProposition' => $result->expectedProposition,
    'statementMatches' => $result->inspection?->statementMatches,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
