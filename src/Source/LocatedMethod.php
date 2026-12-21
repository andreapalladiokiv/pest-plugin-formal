<?php

declare(strict_types=1);

namespace Pest\Formal\Source;

use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Token;

final readonly class LocatedMethod
{
    /**
     * @param  list<Token>  $tokens
     * @param  list<Stmt>  $statements
     */
    public function __construct(
        public MethodSource $source,
        public ClassLike $classNode,
        public ClassMethod $methodNode,
        public string $file,
        public string $sourceCode,
        public array $tokens,
        public array $statements = [],
    ) {}
}
