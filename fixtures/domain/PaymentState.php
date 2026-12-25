<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain;

enum PaymentState: string
{
    case Pending = 'pending';
    case Authorized = 'authorized';
    case Captured = 'captured';
    case Refunded = 'refunded';
}

enum OtherState: string
{
    case Open = 'open';
    case Closed = 'closed';
}

enum ExtendedPaymentState: string
{
    case Pending = 'pending';
    case Authorized = 'authorized';
    case Captured = 'captured';
    case Refunded = 'refunded';
    case Chargeback = 'chargeback';
}

enum Currency: string
{
    case USD = 'USD';
    case EUR = 'EUR';
}

final readonly class Money
{
    public function __construct(
        public int $minorUnits,
        public Currency $currency,
    ) {}

    public function subtract(self $other): SubtractionOutcome
    {
        if ($this->currency !== $other->currency) {
            return SubtractionOutcome::currencyMismatch($this->currency, $other->currency);
        }

        return SubtractionOutcome::ok(new self($this->minorUnits - $other->minorUnits, $this->currency));
    }
}

enum SubtractionOutcomeKind: string
{
    case Ok = 'ok';
    case CurrencyMismatch = 'currency_mismatch';
}

final readonly class SubtractionOutcome
{
    private function __construct(
        public SubtractionOutcomeKind $kind,
        public ?Money $money,
        public ?Currency $leftCurrency,
        public ?Currency $rightCurrency,
    ) {}

    public static function ok(Money $money): self
    {
        return new self(SubtractionOutcomeKind::Ok, $money, null, null);
    }

    public static function currencyMismatch(Currency $left, Currency $right): self
    {
        return new self(SubtractionOutcomeKind::CurrencyMismatch, null, $left, $right);
    }
}


final readonly class NestedInner
{
    public function __construct(public int $value) {}
}

final readonly class NestedOuter
{
    public function __construct(public NestedInner $inner) {}
}
