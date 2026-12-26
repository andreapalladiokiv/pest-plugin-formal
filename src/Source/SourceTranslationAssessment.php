<?php

declare(strict_types=1);

namespace Pest\Formal\Source;

/**
 * The reviewed outcome of evaluating automatic PHP source translation.
 *
 * Source translation is fail-closed: only declarations in the explicitly
 * supported subset could ever be extracted, and every other construct yields
 * an `unsupported` diagnostic. The current decision is NO-GO for automatic
 * translation in 1.0, so no PHP method body is translated into a proof
 * obligation and the typed expression DSL/model adapter remains the supported
 * boundary.
 */
final readonly class SourceTranslationAssessment
{
    /**
     * Source constructs currently accepted for proof extraction (none).
     *
     * @var list<string>
     */
    public const array SUPPORTED_SOURCE_SYNTAX = [];

    /**
     * The restricted candidate subset evaluated in the ADR. These constructs
     * were considered for a future translator, not accepted today.
     *
     * @var list<string>
     */
    public const array CANDIDATE_SOURCE_SYNTAX = [
        'declare(strict_types=1) with a final class and one straight-line method',
        'named parameters typed int or bool and an int or bool return type',
        'pure integer literals and Boolean literals true/false',
        'return of a single expression using +, -, <, <=, >, >=, ===, !== and &&',
        'parentheses following PHP precedence without implicit coercion',
    ];

    /**
     * Constructs rejected with a source-located diagnostic.
     *
     * @var list<string>
     */
    public const array REJECTED_SOURCE_SYNTAX = [
        'loose comparisons (==, !=) and all casts',
        'function, method, constructor and dynamic calls',
        'assignments, references and mutations',
        'strings, floats, arrays, objects, property access and nullables',
        'control flow (if, match, loops, try/catch), throw and goto',
        'arithmetic that can leave the declared 64-bit range before promotion',
        'any implicit coercion outside declare(strict_types=1)',
    ];

    /**
     * @var list<string>
     */
    public const array TRUSTED_COMPONENTS = [
        'PHP 8.4 CLI on the declared 64-bit target platform',
        'nikic/php-parser AST parsing without executing user source',
        'the typed unbounded-integer expression model evaluated independently of PHP',
        'pinned Lean 4.37.1 with the standard axiom policy and existing theorem verifier',
        'the reviewer-maintained source subset and fail-closed rejection list',
    ];

    /**
     * @var list<string>
     */
    public const array FAIL_CLOSED_RULES = [
        'unsupported syntax is rejected with file:line:column and never approximated',
        'no method is translated while the decision is no_go; callers receive unsupported',
        'overflow promotion, strict-type failures and exceptional paths are never modeled as unbounded integer arithmetic',
        'a failed proof, timeout or missing toolchain is never reported as a refutation or a proof',
        'release of any future translation path requires a new reviewed ADR and differential tests against PHP behavior',
    ];

    public function __construct(
        public TranslationDecision $decision = TranslationDecision::NoGo,
        public string $rationale = 'Observed PHP 8.4 arithmetic promotes overflowing integers to float, while strict return types raise TypeError and intdiv raises ArithmeticError/DivisionByZeroError; the unbounded expression model cannot faithfully claim proofs about extracted method bodies without a separately reviewed translation and exception model.',
        public PhpTargetPlatform $platform = new PhpTargetPlatform(),
    ) {
        $this->platform->assertRuntimeMatches();
    }

    public static function current(): self
    {
        return new self();
    }

    public function isApproved(): bool
    {
        return $this->decision === TranslationDecision::Go;
    }

    public function supportsSourceTranslation(): bool
    {
        return $this->isApproved() && $this->supportedSyntax() !== [];
    }

    /**
     * @return list<string>
     */
    public function supportedSyntax(): array
    {
        return self::SUPPORTED_SOURCE_SYNTAX;
    }

    public function describe(): string
    {
        $supportedSyntax = $this->supportedSyntax();
        $supportedSummary = $supportedSyntax === [] ? '(none)' : implode('; ', $supportedSyntax);
        $lines = [
            'Decision: ' . $this->decision->value,
            'Target: ' . $this->platform->describe(),
            'Rationale: ' . $this->rationale,
            'Supported source syntax: ' . $supportedSummary,
            'Trusted components:',
            ...array_map(static fn(string $item): string => "  - {$item}", self::TRUSTED_COMPONENTS),
            'Fail-closed rules:',
            ...array_map(static fn(string $item): string => "  - {$item}", self::FAIL_CLOSED_RULES),
        ];

        return implode("\n", $lines);
    }
}
