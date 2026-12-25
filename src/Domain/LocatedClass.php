<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use Pest\Formal\Expression\SourceSpan;
use PhpParser\Node\Stmt\ClassLike;

/**
 * @api
 */
final readonly class LocatedClass
{
    /**
     * @param  array<string, string>  $imports  Lowercase alias => fully qualified import name.
     */
    public function __construct(
        public string $class,
        public string $file,
        public string $source,
        public ClassLike $classNode,
        public SourceSpan $span,
        public array $imports = [],
    ) {}
}
