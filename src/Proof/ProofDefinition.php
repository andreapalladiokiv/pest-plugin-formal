<?php

declare(strict_types=1);

namespace Pest\Formal\Proof;

use Closure;
use InvalidArgumentException;
use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Dsl\VariableDeclaration;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Property\PropertyVerifier;
use Pest\Formal\Verification\AxiomPolicy;
use Pest\Formal\Verification\TheoremVerifier;
use Pest\Formal\Verification\VerificationResult;
use PHPUnit\Framework\Assert;

/**
 * @api
 */
final class ProofDefinition
{
    private string $projectDirectory;

    private ?string $explicitProjectDirectory = null;

    private ?string $module = null;

    private float $timeoutSeconds = 120.0;

    /** @var list<VariableBinding>|null */
    private ?array $variableBindings = null;

    private ?Closure $assumptionClosure = null;

    private ?Closure $conclusionClosure = null;

    /** @var array<string, mixed>|null */
    private ?array $satisfyingAssignment = null;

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
        $this->explicitProjectDirectory = $projectDirectory;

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

    /**
     * Declares named mathematical variables for a property theorem. Named
     * arguments become the DSL variable names, for example
     * `->forAll(captured: integer(), amount: integer())`.
     */
    public function forAll(VariableDeclaration ...$bindings): self
    {
        $resolved = [];

        foreach ($bindings as $name => $declaration) {
            if (! is_string($name) || trim($name) === '') {
                throw new InvalidArgumentException('forAll() variables must be named, for example captured: integer().');
            }

            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                throw new InvalidArgumentException("Invalid property variable name: {$name}");
            }

            $resolved[] = $declaration->bind($name);
        }

        if ($resolved === []) {
            throw new InvalidArgumentException('forAll() requires at least one named variable.');
        }

        $this->variableBindings = $resolved;

        return $this;
    }

    public function assuming(Closure $assumption): self
    {
        $this->assumptionClosure = $assumption;

        return $this;
    }

    public function that(Closure $conclusion): self
    {
        $this->conclusionClosure = $conclusion;

        return $this;
    }

    /**
     * Supplies a concrete candidate assignment for the property assumptions.
     * It is rechecked by DeclaredSemantics during verification and is never
     * accepted unless it satisfies the assumptions under the declared
     * unbounded-integer semantics.
     *
     * @param  array<string, mixed>  $assignments
     */
    public function satisfiedBy(array $assignments): self
    {
        $this->satisfyingAssignment = $assignments;

        return $this;
    }

    public function isProperty(): bool
    {
        return $this->variableBindings !== null
            || $this->assumptionClosure !== null
            || $this->conclusionClosure !== null
            || $this->satisfyingAssignment !== null;
    }

    public function property(): \Pest\Formal\Dsl\PropertySpecification
    {
        if ($this->variableBindings === null) {
            throw new InvalidArgumentException('Property proof requires forAll(...) variable declarations.');
        }

        if ($this->assumptionClosure === null) {
            throw new InvalidArgumentException('Property proof requires assuming(fn (...) => ...).');
        }

        if ($this->conclusionClosure === null) {
            throw new InvalidArgumentException('Property proof requires that(fn (...) => ...).');
        }

        if ($this->expectedProposition !== null) {
            throw new InvalidArgumentException('Property proofs use assuming() and that(); do not combine them with expect().');
        }

        $property = (new PropertyParser())->parse(
            $this->declaration,
            $this->variableBindings,
            $this->assumptionClosure,
            $this->conclusionClosure,
        );

        return $this->satisfyingAssignment === null
            ? $property
            : $property->satisfiedBy($this->satisfyingAssignment);
    }

    public function verify(): VerificationResult
    {
        if ($this->isProperty()) {
            return (new PropertyVerifier())->verify(
                property: $this->property(),
                timeoutSeconds: $this->timeoutSeconds,
                temporaryBaseDirectory: $this->explicitProjectDirectory,
            );
        }

        $project = new LeanProject(
            directory: $this->projectDirectory,
            module: $this->resolvedModule(),
            timeoutSeconds: $this->timeoutSeconds,
        );

        return (new TheoremVerifier())->verify(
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

        Assert::assertTrue($result->isVerified());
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
