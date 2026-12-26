<?php

declare(strict_types=1);

namespace Pest\Formal\Cache;

use Closure;
use RuntimeException;

/**
 * Content-addressed file cache with per-key advisory locking and atomic
 * replacement. Concurrent readers see either the old complete artifact or the
 * new complete artifact; truncated, corrupt or orphaned temporary files are
 * ignored and cleaned up when the key is rewritten.
 *
 * @internal
 */
final class ArtifactCache
{
    public const string SCHEMA = 'pest-formal-cache-artifact';

    public const int VERSION = 1;

    private const string NAMESPACE_PATTERN = '/^[a-z0-9][a-z0-9_-]*$/';

    private const string KEY_PATTERN = '/^[a-f0-9]{64}$/';

    public function __construct(public readonly string $directory) {}

    /**
     * Resolves the default project cache. Set PEST_FORMAL_CACHE_DIR to share a
     * cache explicitly, or PEST_FORMAL_DISABLE_CACHE=1 to disable it.
     */
    public static function default(): ?self
    {
        $disabled = getenv('PEST_FORMAL_DISABLE_CACHE');

        if ($disabled === '1' || $disabled === 'true' || $disabled === 'TRUE') {
            return null;
        }

        $configured = getenv('PEST_FORMAL_CACHE_DIR');

        if (is_string($configured) && trim($configured) !== '') {
            return new self($configured);
        }

        $cwd = getcwd();
        $base = $cwd === false ? '.' : $cwd;

        return new self(rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.formal-cache');
    }

    /**
     * Returns the payload for a valid, checksummed artifact, or null on a miss
     * or any corrupt/truncated artifact.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $namespace, string $key, ?Closure $validator = null): ?array
    {
        $path = $this->artifactPath($namespace, $key);

        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        if (! is_string($contents) || $contents === '') {
            return null;
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (! is_array($decoded)
            || ($decoded['schema'] ?? null) !== self::SCHEMA
            || ($decoded['version'] ?? null) !== self::VERSION
            || ($decoded['namespace'] ?? null) !== $namespace
            || ($decoded['key'] ?? null) !== $key
            || ! is_array($decoded['payload'] ?? null)
            || ! is_string($decoded['payloadHash'] ?? null)) {
            return null;
        }

        $payload = $decoded['payload'];

        try {
            $expectedHash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } catch (\JsonException) {
            return null;
        }

        if (! hash_equals($expectedHash, $decoded['payloadHash'])) {
            return null;
        }

        if ($validator !== null && $validator($payload) !== true) {
            return null;
        }

        return $payload;
    }

    /**
     * Stores an artifact atomically. Returns false when the cache directory is
     * not writable; callers continue without caching in that case.
     *
     * @param  array<string, mixed>  $payload
     */
    public function put(string $namespace, string $key, array $payload): bool
    {
        $lock = $this->openLock($namespace, $key);

        if ($lock === null) {
            return false;
        }

        try {
            return $this->writeUnlocked($namespace, $key, $payload);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Returns a cached payload or computes and stores it while holding a
     * per-key exclusive lock. The callback may return null to skip storing a
     * transient result (for example a timeout or missing toolchain) while the
     * caller still receives the computed value through the referenced output.
     *
     * @param  Closure(): (array<string, mixed>|null)  $compute
     * @param  (Closure(array<string, mixed>): bool)|null  $validator
     * @return array{payload: array<string, mixed>|null, hit: bool, key: string}
     */
    public function remember(string $namespace, string $key, Closure $compute, ?Closure $validator = null): array
    {
        $this->assertKey($namespace, $key);

        $cached = $this->get($namespace, $key, $validator);

        if ($cached !== null) {
            return ['payload' => $cached, 'hit' => true, 'key' => $key];
        }

        $lock = $this->openLock($namespace, $key);

        if ($lock === null) {
            $payload = $compute();

            return ['payload' => $payload, 'hit' => false, 'key' => $key];
        }

        try {
            $cached = $this->get($namespace, $key, $validator);

            if ($cached !== null) {
                return ['payload' => $cached, 'hit' => true, 'key' => $key];
            }

            $payload = $compute();

            if (is_array($payload)) {
                $this->writeUnlocked($namespace, $key, $payload);
            }

            return ['payload' => $payload, 'hit' => false, 'key' => $key];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function artifactPath(string $namespace, string $key): string
    {
        $this->assertKey($namespace, $key);

        return rtrim($this->directory, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'v' . self::VERSION
            . DIRECTORY_SEPARATOR . $namespace
            . DIRECTORY_SEPARATOR . substr($key, 0, 2)
            . DIRECTORY_SEPARATOR . $key . '.json';
    }

    public function lockPath(string $namespace, string $key): string
    {
        $this->assertKey($namespace, $key);

        return rtrim($this->directory, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'locks'
            . DIRECTORY_SEPARATOR . $namespace
            . DIRECTORY_SEPARATOR . $key . '.lock';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function writeUnlocked(string $namespace, string $key, array $payload): bool
    {
        $path = $this->artifactPath($namespace, $key);
        $directory = dirname($path);

        if (! $this->ensureDirectory($directory)) {
            return false;
        }

        // A previous writer may have been interrupted after creating its
        // temporary file. Writers for this key are serialized by the lock, so
        // removing those leftovers is safe.
        $staleTemporaryFiles = glob($path . '.*.tmp');

        if ($staleTemporaryFiles === false) {
            $staleTemporaryFiles = [];
        }

        foreach ($staleTemporaryFiles as $stale) {
            @unlink($stale);
        }

        try {
            $encodedPayload = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException) {
            return false;
        }

        $envelope = [
            'schema' => self::SCHEMA,
            'version' => self::VERSION,
            'namespace' => $namespace,
            'key' => $key,
            'payload' => $payload,
            'payloadHash' => hash('sha256', $encodedPayload),
        ];

        try {
            $contents = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        } catch (\JsonException) {
            return false;
        }

        $temporary = $path . '.' . getmypid() . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $handle = @fopen($temporary, 'wb');

        if ($handle === false) {
            return false;
        }

        $written = @fwrite($handle, $contents);
        $flushed = $written === strlen($contents) && @fflush($handle);

        if ($flushed && function_exists('fsync')) {
            @fsync($handle);
        }

        @fclose($handle);

        if (! $flushed) {
            @unlink($temporary);

            return false;
        }

        @chmod($temporary, 0o644);

        if (! @rename($temporary, $path)) {
            @unlink($temporary);

            return false;
        }

        return true;
    }

    /**
     * @return resource|null
     */
    private function openLock(string $namespace, string $key)
    {
        $lockPath = $this->lockPath($namespace, $key);

        if (! $this->ensureDirectory(dirname($lockPath))) {
            return null;
        }

        $handle = @fopen($lockPath, 'ce');

        if ($handle === false) {
            return null;
        }

        if (! flock($handle, LOCK_EX)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    private function ensureDirectory(string $directory): bool
    {
        if (is_dir($directory)) {
            return is_writable($directory);
        }

        if (! @mkdir($directory, 0o777, true) && ! is_dir($directory)) {
            return false;
        }

        return is_writable($directory);
    }

    private function assertKey(string $namespace, string $key): void
    {
        if (preg_match(self::NAMESPACE_PATTERN, $namespace) !== 1) {
            throw new RuntimeException("Invalid cache namespace: {$namespace}");
        }

        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new RuntimeException("Invalid cache key: {$key}");
        }
    }
}
