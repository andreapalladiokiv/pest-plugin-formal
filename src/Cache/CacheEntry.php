<?php

declare(strict_types=1);

namespace Pest\Formal\Cache;

/**
 * Result of a content-addressed cache lookup or remember() operation.
 *
 * @internal
 */
final readonly class CacheEntry
{
    /**
     * @param  array<string, mixed>|null  $payload
     */
    public function __construct(
        public ?array $payload,
        public bool $hit,
        public string $key,
    ) {}
}
