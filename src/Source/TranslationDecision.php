<?php

declare(strict_types=1);

namespace Pest\Formal\Source;

enum TranslationDecision: string
{
    case Go = 'go';
    case NoGo = 'no_go';
}
