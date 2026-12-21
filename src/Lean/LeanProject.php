<?php

declare(strict_types=1);

namespace Pest\Formal\Lean;

/**
 * @api
 */
final readonly class LeanProject
{
    /**
     * @param  array<string, string|false>  $environment
     */
    public function __construct(
        public string $directory,
        public string $module,
        public string $leanBinary = 'lean',
        public string $lakeBinary = 'lake',
        public float $timeoutSeconds = 120.0,
        public ?string $tempDirectory = null,
        public array $environment = [],
    ) {}
}
