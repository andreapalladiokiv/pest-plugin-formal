<?php

declare(strict_types=1);

namespace Pest\Formal\Proof;

use InvalidArgumentException;
use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Verification\AxiomPolicy;
use Pest\Formal\Verification\TheoremVerifier;
use Pest\Formal\Verification\VerificationResult;
use PHPUnit\Framework\Assert;

final class ProofDefinition
{
    private string $projectDirectory;

    private ?string $module = null;

    private float $timeoutSeconds = 120.0;

    public function __construct(
        private readonly string $declaration,
        private ?string $expectedProposition = null,
    ) {
        $cwd = getcwd();
        $this->projectDirectory = $cwd === false ? '.' : $cwd;
    }

    public function in(string $projectDirectory): self
    {
        if (trim($projectDirectory) === '') {
            throw new InvalidArgumentException('Lean project directory must not be empty.');
        }

        $this->projectDirectory = $projectDirectory;

        return $this;
    }

    public function module(string $module): self
    {
        if (trim($module) === '') {
            throw new InvalidArgumentException('Lean module must not be empty.');
        }

        $this->module = $module;

        return $this;
    }

    public function expect(string $proposition): self
    {
        $this->expectedProposition = $proposition;

        return $this;
    }

    public function timeout(float $seconds): self
    {
        if ($seconds <= 0) {
            throw new InvalidArgumentException('Proof timeout must be greater than zero.');
        }

        $this->timeoutSeconds = $seconds;

        return $this;
    }

    public function verify(): VerificationResult
    {
        $project = new LeanProject(
            directory: $this->projectDirectory,
            module: $this->resolvedModule(),
            timeoutSeconds: $this->timeoutSeconds,
        );

        return (new TheoremVerifier)->verify(
            project: $project,
            declaration: $this->declaration,
            expectedProposition: $this->expectedProposition,
            policy: AxiomPolicy::standard(),
        );
    }

    public function assertVerified(): void
    {
        $result = $this->verify();

        if (! $result->isVerified()) {
            throw new ProofVerificationFailed($result);
        }

        Assert::assertTrue(true);
    }

    private function resolvedModule(): string
    {
        if ($this->module !== null) {
            return $this->module;
        }

        $separator = strrpos($this->declaration, '.');

        if ($separator === false || $separator === 0) {
            throw new InvalidArgumentException(
                "Cannot infer a Lean module from declaration \"{$this->declaration}\"; call module() explicitly.",
            );
        }

        return substr($this->declaration, 0, $separator);
    }
}
