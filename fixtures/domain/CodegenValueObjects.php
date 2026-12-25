<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain\Collisions;

final readonly class Type
{
    public function __construct(
        public int $rec,
        public int $mk,
    ) {}
}
