<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

use Pest\Formal\Verification\AxiomPolicy;

/**
 * A declarative verification check used by report runners and manifests.
 *
 * @api
 */
final readonly class CheckDefinition
{
    /**
     * @param  array<string, string|false>  $environment
     */
    public function __construct(
        public string $id,
        public string $name,
        public bool $required,
        public CheckKind $kind,
        public string $projectDirectory = '',
        public string $module = '',
        public string $declaration = '',
        public ?string $expectedProposition = null,
        public ?string $specPath = null,
        public ?float $timeoutSeconds = null,
        public ?AxiomPolicy $axiomPolicy = null,
        public string $leanBinary = 'lean',
        public string $lakeBinary = 'lake',
        public ?string $leanToolchain = null,
        public array $environment = [],
        public ?string $replayCommand = null,
    ) {}
}
