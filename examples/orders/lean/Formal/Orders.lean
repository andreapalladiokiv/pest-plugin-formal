/-!
Explicit Lean model of the stateful order/inventory transition system.

It mirrors the PHP `OrderMachine` command/event rules: all five actions are
commands, invalid actions produce `rejected` (a no-op state), reservations
consume one stock unit into the reserved bucket, deliveries move one reserved
unit into delivered, and cancellations release any reserved unit back to stock.
-/
namespace Formal.Orders

inductive OrderStatus where
  | pending
  | reserved
  | paid
  | shipped
  | delivered
  | cancelled
  deriving DecidableEq, BEq, Repr

inductive OrderAction where
  | reserve
  | pay
  | ship
  | deliver
  | cancel
  deriving DecidableEq, BEq, Repr

inductive OrderEvent where
  | reserved
  | paid
  | shipped
  | delivered
  | cancelled
  | rejected
  deriving DecidableEq, BEq, Repr

structure OrderState where
  status : OrderStatus
  stock : Int
  reserved : Int
  delivered : Int
  deriving DecidableEq, BEq, Repr

def initial (stock : Int) : OrderState :=
  { status := .pending, stock := stock, reserved := 0, delivered := 0 }

def eventFor (s : OrderState) (action : OrderAction) : OrderEvent :=
  match s.status with
  | .pending =>
      match action with
      | .reserve => if s.stock > 0 then .reserved else .rejected
      | .cancel => .cancelled
      | _ => .rejected
  | .reserved =>
      match action with
      | .pay => .paid
      | .cancel => .cancelled
      | _ => .rejected
  | .paid =>
      match action with
      | .ship => .shipped
      | _ => .rejected
  | .shipped =>
      match action with
      | .deliver => .delivered
      | _ => .rejected
  | .delivered => .rejected
  | .cancelled => .rejected

def applyEvent (s : OrderState) : OrderEvent → OrderState
  | .reserved =>
      { s with status := .reserved, stock := s.stock - 1, reserved := s.reserved + 1 }
  | .paid => { s with status := .paid }
  | .shipped => { s with status := .shipped }
  | .delivered =>
      { s with status := .delivered, reserved := s.reserved - 1, delivered := s.delivered + 1 }
  | .cancelled =>
      { s with status := .cancelled, stock := s.stock + s.reserved, reserved := 0 }
  | .rejected => s

theorem applyEvent_total (s : OrderState) (event : OrderEvent) :
    (applyEvent s event).stock + (applyEvent s event).reserved +
        (applyEvent s event).delivered =
      s.stock + s.reserved + s.delivered := by
  cases event <;> simp [applyEvent] <;> omega

theorem eventFor_applyEvent_delivered_terminal (s : OrderState) (action : OrderAction)
    (h : s.delivered = 0 ∨ s.status = OrderStatus.delivered) :
    (applyEvent s (eventFor s action)).delivered = 0 ∨
      (applyEvent s (eventFor s action)).status = OrderStatus.delivered := by
  rcases s with ⟨status, stock, reserved, delivered⟩
  cases status <;> cases action <;>
    simp_all [eventFor, applyEvent]
  by_cases hstock : 0 < stock
  · simp [hstock]
  · have hnot : ¬ (0 < stock) := hstock
    simp [hnot]

theorem eventFor_applyEvent_reservation_matches (s : OrderState) (action : OrderAction)
    (h :
      ((s.status = OrderStatus.reserved ∨ s.status = OrderStatus.paid ∨
          s.status = OrderStatus.shipped) → s.reserved = 1) ∧
      ((s.status = OrderStatus.pending ∨ s.status = OrderStatus.delivered ∨
          s.status = OrderStatus.cancelled) → s.reserved = 0)) :
    (((applyEvent s (eventFor s action)).status = OrderStatus.reserved ∨
        (applyEvent s (eventFor s action)).status = OrderStatus.paid ∨
        (applyEvent s (eventFor s action)).status = OrderStatus.shipped) →
        (applyEvent s (eventFor s action)).reserved = 1) ∧
      (((applyEvent s (eventFor s action)).status = OrderStatus.pending ∨
        (applyEvent s (eventFor s action)).status = OrderStatus.delivered ∨
        (applyEvent s (eventFor s action)).status = OrderStatus.cancelled) →
        (applyEvent s (eventFor s action)).reserved = 0) := by
  rcases s with ⟨status, stock, reserved, delivered⟩
  cases status <;> cases action <;>
    simp_all [eventFor, applyEvent]
  by_cases hstock : 0 < stock
  · simp [hstock]
  · have hnot : ¬ (0 < stock) := hstock
    simp [hnot]

end Formal.Orders
