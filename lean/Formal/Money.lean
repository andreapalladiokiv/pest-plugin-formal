/-
Immutable Money value object with integer minor units and a Currency enum.
Structural equality is field-wise and never PHP object identity. Subtraction
returns either an ok Money or an explicit currency-mismatch outcome.
-/
namespace Formal.Money

inductive Currency where
  | usd
  | eur
  deriving DecidableEq, BEq, Repr

structure Money where
  minorUnits : Int
  currency : Currency
  deriving DecidableEq, BEq, Repr

inductive SubtractionOutcome where
  | ok (money : Money)
  | currencyMismatch (left right : Currency)
  deriving DecidableEq, BEq, Repr

def subtract (left right : Money) : SubtractionOutcome :=
  match left.currency, right.currency with
  | .usd, .usd => .ok { minorUnits := left.minorUnits - right.minorUnits, currency := .usd }
  | .eur, .eur => .ok { minorUnits := left.minorUnits - right.minorUnits, currency := .eur }
  | c1, c2 => .currencyMismatch c1 c2

theorem subtract_same_currency (a b : Money) (h : a.currency = b.currency) :
    ∃ m : Money,
      subtract a b = .ok m ∧
      m.minorUnits = a.minorUnits - b.minorUnits ∧
      m.currency = a.currency := by
  cases a with
  | mk au ac =>
  cases b with
  | mk bu bc =>
  cases ac <;> cases bc <;> simp_all [subtract]

theorem subtract_currency_mismatch (a b : Money) (h : a.currency ≠ b.currency) :
    subtract a b = .currencyMismatch a.currency b.currency := by
  cases a with
  | mk au ac =>
  cases b with
  | mk bu bc =>
  cases ac <;> cases bc <;> simp_all [subtract]

theorem same_currency_subtraction :
    subtract
      { minorUnits := 1000, currency := .usd }
      { minorUnits := 400, currency := .usd } =
    .ok { minorUnits := 600, currency := .usd } := by decide

theorem explicit_currency_mismatch_outcome :
    subtract
      { minorUnits := 1000, currency := .usd }
      { minorUnits := 400, currency := .eur } =
    .currencyMismatch .usd .eur := by decide

theorem structural_equality_not_identity :
    ({ minorUnits := 100, currency := .usd } : Money) =
      { minorUnits := 100, currency := .usd } := by decide

theorem different_currency_not_equal :
    ({ minorUnits := 100, currency := .usd } : Money) ≠
      { minorUnits := 100, currency := .eur } := by decide

end Formal.Money
