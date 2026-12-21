<?php

declare(strict_types=1);

namespace Pest\Formal\Lean;

/**
 * @api
 */
enum DeclarationKind: string
{
    case Theorem = 'theorem';
    case Definition = 'definition';
    case Axiom = 'axiom';
    case Opaque = 'opaque';
    case Inductive = 'inductive';
    case Constructor = 'constructor';
    case Recursor = 'recursor';
    case Quotient = 'quotient';
    case Other = 'other';

    public static function fromLean(string $kind): self
    {
        return self::tryFrom($kind) ?? self::Other;
    }
}
