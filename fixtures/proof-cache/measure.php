<?php

declare(strict_types=1);

use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Verification\TheoremVerifier;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$root = dirname(__DIR__, 2);
$work = $root . '/build/tests/proof-cache-measure';
$project = $work . '/project';
$cache = $work . '/cache';

$remove = static function (string $directory): void {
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
};

$copy = static function (string $source, string $destination): void {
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
            copy($item->getPathname(), $target);
        }
    }
};

$remove($work);
$copy($root . '/tests/Fixtures/proof-cache', $project);
$remove($project . '/fake');
@unlink($project . '/worker.php');

$verifier = new TheoremVerifier();
$leanProject = new LeanProject($project, 'CacheRoot');

$coldStart = hrtime(true);
$cold = $verifier->verify($leanProject, 'CacheRoot.imported', '2 + 2 = 4', cacheDirectory: $cache);
$coldSeconds = (hrtime(true) - $coldStart) / 1_000_000_000;

$warmSamples = [];
$warm = null;

for ($iteration = 0; $iteration < 5; $iteration++) {
    $start = hrtime(true);
    $warm = $verifier->verify($leanProject, 'CacheRoot.imported', '2 + 2 = 4', cacheDirectory: $cache);
    $warmSamples[] = (hrtime(true) - $start) / 1_000_000_000;
}

$warmAverage = array_sum($warmSamples) / count($warmSamples);

if ($cold->status->value !== 'verified' || $warm === null || ! $warm->isCacheHit()) {
    fwrite(STDERR, "Cold/warm measurement failed: cold={$cold->status->value}, warmHit=" . ($warm?->isCacheHit() ? 'yes' : 'no') . "\n");
    exit(1);
}

$artifact = glob($cache . '/v1/lean-proof/*/*.json') ?: [];

printf("Project: %s\n", $project);
printf("Cache: %s (%d artifact)\n", $cache, count($artifact));
printf("Cache key: %s\n", (string) $cold->cacheKey);
printf("Cold run: %.3f s\n", $coldSeconds);
printf("Warm runs (5): %.4f s average (%.4f, %.4f, %.4f, %.4f, %.4f)\n", $warmAverage, ...$warmSamples);
printf("Speedup: %.0fx\n", $warmAverage > 0 ? $coldSeconds / $warmAverage : 0.0);
