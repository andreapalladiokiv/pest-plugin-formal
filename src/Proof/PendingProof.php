<?php

declare(strict_types=1);

namespace Pest\Formal\Proof;

use Pest\PendingCalls\TestCall;

final class PendingProof
{
    public function __construct(
        private readonly TestCall $test,
        private readonly ProofDefinition $definition,
    ) {}

    public function in(string $projectDirectory): self
    {
        $this->definition->in($projectDirectory);

        return $this;
    }

    public function module(string $module): self
    {
        $this->definition->module($module);

        return $this;
    }

    public function expect(string $proposition): self
    {
        $this->definition->expect($proposition);

        return $this;
    }

    public function timeout(float $seconds): self
    {
        $this->definition->timeout($seconds);

        return $this;
    }
}
