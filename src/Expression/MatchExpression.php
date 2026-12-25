<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

use InvalidArgumentException;

/**
 * Exhaustive match expression over a finite enum. All branches are checked
 * against the enum's declared cases by the parser; this class preserves the
 * resolved arms for formatting, semantics and Lean generation.
  * @api
  */
final readonly class MatchExpression implements Expression
{
    /** @var non-empty-list<MatchArm> */
    public array $arms;

    /**
     * @param  array<array-key, mixed>  $arms
     */
    public function __construct(
        public Expression $subject,
        array $arms,
        public SourceSpan $span,
    ) {
        $subjectClass = ExpressionDescriptions::enumClass($subject);

        if ($subject->type() !== ExpressionType::Enum || $subjectClass === null) {
            throw new InvalidArgumentException('Match subject must be a typed finite enum expression.');
        }

        if (! array_is_list($arms)) {
            throw new InvalidArgumentException('Match expression arms must be a list of MatchArm instances.');
        }

        if ($arms === []) {
            throw new InvalidArgumentException('A match expression must contain at least one branch.');
        }

        $resolved = [];

        foreach ($arms as $arm) {
            if (! $arm instanceof MatchArm) {
                throw new InvalidArgumentException('Match expression arms must contain only MatchArm instances.');
            }

            $resolved[] = $arm;
        }

        $arms = $resolved;
        $this->arms = $arms;
        $seen = [];
        $resultType = null;
        $resultEnumClass = null;

        foreach ($arms as $arm) {
            foreach ($arm->cases as $case) {
                if ($case->enumClass !== $subjectClass) {
                    throw new InvalidArgumentException(
                        "Match arm case {$case->label()} does not belong to enum {$subjectClass}.",
                    );
                }

                if (isset($seen[$case->caseName])) {
                    throw new InvalidArgumentException(
                        "Duplicate match arm for {$case->label()}.",
                    );
                }

                $seen[$case->caseName] = true;
            }

            $armType = $arm->result->type();
            $armEnumClass = ExpressionDescriptions::enumClass($arm->result);

            if ($resultType === null) {
                $resultType = $armType;
                $resultEnumClass = $armEnumClass;
            } elseif ($resultType !== $armType) {
                throw new InvalidArgumentException(sprintf(
                    'All match branches must have the same type; found %s and %s.',
                    $resultType->value,
                    $armType->value,
                ));
            } elseif ($armType === ExpressionType::Enum && $resultEnumClass !== $armEnumClass) {
                throw new InvalidArgumentException(sprintf(
                    'All enum-returning match branches must have the same enum type; found %s and %s.',
                    $resultEnumClass ?? 'unknown',
                    $armEnumClass ?? 'unknown',
                ));
            }
        }
    }

    public function type(): ExpressionType
    {
        return $this->arms[0]->result->type();
    }

    public function enumClass(): ?string
    {
        return $this->type() === ExpressionType::Enum
            ? ExpressionDescriptions::enumClass($this->arms[0]->result)
            : null;
    }

    public function span(): SourceSpan
    {
        return $this->span;
    }
}
