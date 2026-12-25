<?php

declare(strict_types=1);

namespace Pest\Formal\Source;

use RuntimeException;

final class UnsupportedSourceException extends RuntimeException
{
    public function __construct(public readonly SourceRejection $rejection)
    {
        parent::__construct($rejection->describe());
    }
}
