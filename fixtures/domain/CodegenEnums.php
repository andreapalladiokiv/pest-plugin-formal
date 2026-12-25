<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain;

enum Type: string
{
    case A = 'a';
    case B = 'b';
}

enum Option
{
    case A;
    case B;
}

enum Kind: string
{
    case Rec = 'rec';
    case Other = 'other';
}
