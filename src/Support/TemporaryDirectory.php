<?php

declare(strict_types=1);

namespace Pest\Formal\Support;

use RuntimeException;

/**
 * @internal
 */
final class TemporaryDirectory
{
    private bool $removed = false;

    private function __construct(private readonly string $path) {}

    public static function create(?string $baseDirectory = null, string $prefix = 'pest-formal-'): self
    {
        $base = $baseDirectory ?? sys_get_temp_dir();

        if (! is_dir($base) && ! mkdir($base, 0o777, true) && ! is_dir($base)) {
            throw new RuntimeException("Unable to create temporary base directory: {$base}");
        }

        $path = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));

        if (! mkdir($path, 0o700)) {
            throw new RuntimeException("Unable to create temporary directory: {$path}");
        }

        return new self($path);
    }

    public function path(): string
    {
        return $this->path;
    }

    public function remove(): void
    {
        if ($this->removed) {
            return;
        }

        $this->removed = true;

        if (! is_dir($this->path)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $itemPath = $item->getPathname();

            if ($item->isDir() && ! $item->isLink()) {
                rmdir($itemPath);
            } else {
                unlink($itemPath);
            }
        }

        rmdir($this->path);
    }

    public function __destruct()
    {
        $this->remove();
    }
}
