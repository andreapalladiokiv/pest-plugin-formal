<?php

declare(strict_types=1);

namespace Pest\Formal\Source;

enum ExtractionStatus: string
{
    case Extracted = 'extracted';
    case Rejected = 'rejected';
}
