<?php

declare(strict_types=1);

namespace Pest\Formal\Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class Tools
{
    public static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    public static function buildDirectory(string $name): string
    {
        $directory = self::root() . '/build/tests/' . $name;

        self::removeDirectory($directory);
        self::ensureDirectory($directory);

        return $directory;
    }

    public static function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! mkdir($directory, 0o777, true) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create directory: {$directory}");
        }
    }


    public static function copyDirectory(string $source, string $destination): void
    {
        self::ensureDirectory($destination);

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($items as $item) {
            $relative = substr($item->getPathname(), strlen(rtrim($source, DIRECTORY_SEPARATOR)) + 1);
            $target = rtrim($destination, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;

            if ($item->isDir()) {
                self::ensureDirectory($target);
            } else {
                self::ensureDirectory(dirname($target));
                copy($item->getPathname(), $target);
                chmod($target, $item->getPerms() & 0o777);
            }
        }
    }

    public static function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $path = $item->getPathname();

            if ($item->isDir() && ! $item->isLink()) {
                rmdir($path);
            } else {
                unlink($path);
            }
        }

        rmdir($directory);
    }

    /**
     * @return list<string>
     */
    public static function composerCommand(): array
    {
        $configured = getenv('FORMAL_COMPOSER');

        if (is_string($configured) && trim($configured) !== '') {
            return self::composerExecutable($configured);
        }

        $composerBinary = getenv('COMPOSER_BINARY');

        if (is_string($composerBinary) && trim($composerBinary) !== '') {
            return self::composerExecutable($composerBinary);
        }

        foreach (['composer', 'composer.phar'] as $candidate) {
            $found = new ExecutableFinder()->find($candidate);

            if ($found !== null) {
                return self::composerExecutable($found);
            }
        }

        return ['composer'];
    }

    /**
     * @return list<string>
     */
    private static function composerExecutable(string $path): array
    {
        return str_ends_with(strtolower($path), '.phar') ? [PHP_BINARY, $path] : [$path];
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string|false>|null  $environment
     */
    public static function run(array $command, string $cwd, ?int $timeout = 300, ?array $environment = null): Process
    {
        $process = new Process($command, $cwd, $environment, null, $timeout);
        $process->run();

        return $process;
    }
}
