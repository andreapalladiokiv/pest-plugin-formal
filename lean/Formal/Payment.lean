/-
Finite payment state machine model. Enum cases map to distinct Lean
constructors, preserving strict case identity independently of any PHP
backing value.
-/
namespace Formal.Payment

inductive PaymentState where
  | pending
  | authorized
  | captured
  | refunded
  deriving DecidableEq, BEq, Repr

/-- The only terminal state in the payment state machine. -/
def isTerminal : PaymentState → Bool
  | .refunded => true
  | _ => false

/-- Explicitly allowed transitions; a refunded payment has no outgoing edge. -/
def allowedTransition : PaymentState → PaymentState → Bool
  | .pending, .authorized => true
  | .authorized, .captured => true
  | .captured, .refunded => true
  | _, _ => false

theorem refunded_is_terminal : isTerminal .refunded = true := by decide

theorem non_refunded_is_not_terminal :
    isTerminal .pending = false ∧
    isTerminal .authorized = false ∧
    isTerminal .captured = false := by decide

theorem terminal_has_no_outgoing_transition (next : PaymentState) :
    allowedTransition .refunded next = false := by
  cases next <;> decide

theorem incorrect_terminal_transition_rejected :
    allowedTransition .refunded .captured = false := by decide

theorem valid_refund_transition :
    allowedTransition .captured .refunded = true := by decide

end Formal.Payment
