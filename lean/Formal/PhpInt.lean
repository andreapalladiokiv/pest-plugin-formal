/-
Formal model of native PHP 8.4 signed 64-bit integer arithmetic.

Mathematical `Int` is unbounded. The PHP target is not: its native signed
range is `-9223372036854775808 .. 9223372036854775807`, overflowing `+`, `-`
and `*` promote to a float instead of wrapping, and `intdiv` has explicit
zero-divisor and `PHP_INT_MIN / -1` exception outcomes.
-/
namespace Formal.PhpInt

/-- Minimum signed 64-bit PHP integer (`PHP_INT_MIN`). -/
def intMin : Int := -9223372036854775808

/-- Maximum signed 64-bit PHP integer (`PHP_INT_MAX`). -/
def intMax : Int := 9223372036854775807

/-- Outcome of a PHP `+`, `-` or `*` operation. -/
inductive ArithOutcome where
  | value (v : Int)
  | overflow
  deriving Repr, DecidableEq, BEq

/-- Outcome of a PHP `intdiv` operation. -/
inductive IntDivOutcome where
  | value (v : Int)
  | divisionByZero
  | arithmeticError
  deriving Repr, DecidableEq, BEq

def inRange (v : Int) : Bool :=
  decide (intMin ≤ v ∧ v ≤ intMax)

def fit (v : Int) : ArithOutcome :=
  if inRange v then .value v else .overflow

def add (a b : Int) : ArithOutcome :=
  fit (a + b)

def sub (a b : Int) : ArithOutcome :=
  fit (a - b)

def mul (a b : Int) : ArithOutcome :=
  fit (a * b)

def intDiv (a b : Int) : IntDivOutcome :=
  if b = 0 then
    .divisionByZero
  else if decide (a = intMin ∧ b = -1) then
    .arithmeticError
  else
    .value (Int.tdiv a b)

/-! General outcome characterisation: an in-range result is the
mathematical integer value, while an out-of-range result is explicit
overflow rather than a wrapped integer. -/

theorem fit_eq_value (v : Int) (h : intMin ≤ v ∧ v ≤ intMax) :
    fit v = .value v := by
  simp [fit, inRange, h]

theorem fit_eq_overflow (v : Int) (h : ¬ (intMin ≤ v ∧ v ≤ intMax)) :
    fit v = .overflow := by
  simp [fit, inRange, h]

theorem fit_value_iff (v r : Int) :
    fit v = .value r ↔ r = v ∧ intMin ≤ r ∧ r ≤ intMax := by
  by_cases h : intMin ≤ v ∧ v ≤ intMax
  · rw [fit_eq_value v h]
    constructor
    · intro heq
      injection heq with hv
      exact ⟨hv.symm, by rw [← hv]; exact h⟩
    · rintro ⟨hr, _⟩
      rw [hr]
  · rw [fit_eq_overflow v h]
    constructor
    · intro hval
      cases hval
    · rintro ⟨hr, hb⟩
      rw [hr] at hb
      exact (h hb).elim

theorem fit_overflow_iff (v : Int) :
    fit v = .overflow ↔ ¬ (intMin ≤ v ∧ v ≤ intMax) := by
  by_cases h : intMin ≤ v ∧ v ≤ intMax
  · rw [fit_eq_value v h]
    simp [h]
  · rw [fit_eq_overflow v h]
    simp [h]

theorem add_value_iff (a b r : Int) :
    add a b = .value r ↔ r = a + b ∧ intMin ≤ r ∧ r ≤ intMax := by
  exact fit_value_iff (a + b) r

theorem add_overflow_iff (a b : Int) :
    add a b = .overflow ↔ ¬ (intMin ≤ a + b ∧ a + b ≤ intMax) := by
  exact fit_overflow_iff (a + b)

theorem sub_overflow_iff (a b : Int) :
    sub a b = .overflow ↔ ¬ (intMin ≤ a - b ∧ a - b ≤ intMax) := by
  exact fit_overflow_iff (a - b)

theorem mul_value_iff (a b r : Int) :
    mul a b = .value r ↔ r = a * b ∧ intMin ≤ r ∧ r ≤ intMax := by
  exact fit_value_iff (a * b) r

theorem mul_overflow_iff (a b : Int) :
    mul a b = .overflow ↔ ¬ (intMin ≤ a * b ∧ a * b ≤ intMax) := by
  exact fit_overflow_iff (a * b)

theorem intDiv_by_zero (a : Int) : intDiv a 0 = .divisionByZero := by
  simp [intDiv]

theorem intDiv_min_neg_one : intDiv intMin (-1) = .arithmeticError := by
  unfold intDiv
  simp [intMin]

theorem intDiv_value_of_safe (a b : Int) (hzero : b ≠ 0)
    (hsafe : ¬ (a = intMin ∧ b = -1)) :
    intDiv a b = .value (Int.tdiv a b) := by
  unfold intDiv
  simp [hzero, hsafe]

/-! Concrete boundary outcomes on both signed bounds. -/

theorem add_max_one_overflow : add intMax 1 = .overflow := by decide

theorem add_min_neg_one_overflow : add intMin (-1) = .overflow := by decide

theorem add_max_zero : add intMax 0 = .value intMax := by decide

theorem add_min_zero : add intMin 0 = .value intMin := by decide

theorem sub_min_one_overflow : sub intMin 1 = .overflow := by decide

theorem sub_max_neg_one_overflow : sub intMax (-1) = .overflow := by decide

theorem sub_max_zero : sub intMax 0 = .value intMax := by decide

theorem sub_min_zero : sub intMin 0 = .value intMin := by decide

theorem mul_min_neg_one_overflow : mul intMin (-1) = .overflow := by decide

theorem mul_max_two_overflow : mul intMax 2 = .overflow := by decide

theorem mul_max_zero : mul intMax 0 = .value 0 := by decide

theorem mul_min_one : mul intMin 1 = .value intMin := by decide

theorem intDiv_min_neg_one_outcome : intDiv intMin (-1) = .arithmeticError := by decide

theorem intDiv_min_zero_outcome : intDiv intMin 0 = .divisionByZero := by decide

theorem intDiv_zero_zero_outcome : intDiv 0 0 = .divisionByZero := by decide

theorem intDiv_max_neg_one_outcome : intDiv intMax (-1) = .value (-intMax) := by decide

theorem intDiv_min_one_outcome : intDiv intMin 1 = .value intMin := by decide

theorem intDiv_min_min_outcome : intDiv intMin intMin = .value 1 := by decide

theorem intDiv_truncates_toward_zero :
    intDiv 7 2 = .value 3 ∧
    intDiv (-7) 2 = .value (-3) ∧
    intDiv 7 (-2) = .value (-3) ∧
    intDiv (-7) (-2) = .value 3 := by
  decide

/-- Mathematical `intMax + 1` is an ordinary integer, and the PHP model
records overflow separately rather than identifying the two. -/
theorem add_max_one_separate_from_math :
    intMax + 1 = 9223372036854775808 ∧ add intMax 1 = .overflow := by
  decide

end Formal.PhpInt
