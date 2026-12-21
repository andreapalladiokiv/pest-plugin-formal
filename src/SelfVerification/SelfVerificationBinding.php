<?php

declare(strict_types=1);

namespace Pest\Formal\SelfVerification;

use InvalidArgumentException;
use Pest\Formal\Expression\ExpressionType;

/**
 * A typed variable in an exported self-verification translation sample.
  * @api
 */
final readonly class SelfVerificationBinding
{
    public function __construct(
        public string $name,
        public string $type,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Self-verification binding name must not be empty.');
        }

        if (! in_array($type, ['integer', 'boolean'], true)) {
            throw new InvalidArgumentException("Unsupported self-verification binding type: {$type}");
        }
    }

    public function expressionType(): ExpressionType
    {
        return $this->type === 'integer' ? ExpressionType::Integer : ExpressionType::Boolean;
    }
}
