<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain;

enum SafeOutcome
{
    case first;
    case second;
    case third;
}

enum KilledFileSystemOutcome
{
    case killed;
    case file_system;
    case permission_denied;
}
