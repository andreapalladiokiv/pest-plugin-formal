<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Expression\ExpressionType;

/**
 * Result of resolving one readable field of a receiver, parameter or result
 * object for a contract condition.
 *
 * @internal
 */
final readonly class ContractFieldResult
{
    private function __construct(
        public ?ExpressionType $type,
        public ?string $enumClass = null,
        public ?string $valueObjectClass = null,
        public bool $readonly = false,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
        public ?string $runtimeFieldName = null,
    ) {}

    public static function ok(
        ExpressionType $type,
        ?string $enumClass = null,
        ?string $valueObjectClass = null,
        bool $readonly = false,
        ?string $runtimeFieldName = null,
    ): self {
        return new self($type, $enumClass, $valueObjectClass, $readonly, runtimeFieldName: $runtimeFieldName);
    }

    public static function error(string $code, string $message): self
    {
        return new self(null, errorCode: $code, errorMessage: $message);
    }

    public function isError(): bool
    {
        return $this->errorCode !== null;
    }
}
