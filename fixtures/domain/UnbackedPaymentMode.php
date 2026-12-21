<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain;

enum UnbackedPaymentMode
{
    case Sandbox;
    case Live;
}
