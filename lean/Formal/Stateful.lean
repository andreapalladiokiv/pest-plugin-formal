/-
Stateful transition layer for the refund model.

Commands are refund requests with an identity and amount. The controlled
outcome is supplied by the environment. Validation and the controlled outcome
are turned into one explicit event, and event application is the only state
update step. This is the Lean counterpart of the PHP stateful helpers used for
base/preservation obligation generation and bounded scenario exploration.
-/
import Formal.Refund

namespace Formal.Refund

/-- Events produced by submitting one refund command with one controlled outcome. -/
inductive RefundEvent where
  | processed (request : RefundRequest)
  | declinedDuplicate (request : RefundRequest)
  | declinedInvalidAmount (request : RefundRequest)
  | declinedExceedsCap (request : RefundRequest)
  | declinedByGateway (request : RefundRequest)
  | missingOutcome (request : RefundRequest)
  deriving Repr, DecidableEq, BEq

/-- Validation and controlled outcome combined into a single event. -/
def eventFor (s : RefundState) (request : RefundRequest) (outcome : Outcome) : RefundEvent :=
  if hasProcessedId s request.id then
    .declinedDuplicate request
  else if request.amount <= 0 then
    .declinedInvalidAmount request
  else if s.refunded + request.amount > s.captured then
    .declinedExceedsCap request
  else
    match outcome with
    | .missing => .missingOutcome request
    | .declined => .declinedByGateway request
    | .processed => .processed request

/-- Event application is the only transition that changes refund state. -/
def applyEvent (s : RefundState) : RefundEvent → RefundState
  | .processed request =>
      { s with
        refunded := s.refunded + request.amount
        processed := s.processed ++ [request] }
  | .declinedByGateway request =>
      { s with declined := s.declined ++ [request] }
  | .declinedDuplicate _ => s
  | .declinedInvalidAmount _ => s
  | .declinedExceedsCap _ => s
  | .missingOutcome _ => s

/-- Applying the event for a command/outcome pair is exactly `submit`. -/
theorem eventFor_applyEvent_eq_submit (s : RefundState) (request : RefundRequest)
    (outcome : Outcome) :
    applyEvent s (eventFor s request outcome) = (submit s request outcome).state := by
  unfold eventFor submit
  split
  · simp [applyEvent]
  · split
    · simp [applyEvent]
    · split
      · simp [applyEvent]
      · cases outcome <;> simp [applyEvent]

/-- Event application preserves the running-counter/sum invariant for every
event, including duplicate, declined, invalid, missing and processed events. -/
theorem applyEvent_refunded_eq_sum (s : RefundState) (event : RefundEvent)
    (h : s.refunded = sumProcessed s.processed) :
    (applyEvent s event).refunded = sumProcessed (applyEvent s event).processed := by
  cases event with
  | processed request =>
      simp only [applyEvent]
      rw [sumProcessed_append, h]
  | declinedDuplicate request => simpa [applyEvent] using h
  | declinedInvalidAmount request => simpa [applyEvent] using h
  | declinedExceedsCap request => simpa [applyEvent] using h
  | declinedByGateway request => simpa [applyEvent] using h
  | missingOutcome request => simpa [applyEvent] using h

/-- Reachable successful refund example driven through command/event
application. -/
def successfulRefundRequest : RefundRequest := { id := 1, amount := 600 }

theorem reachable_successful_refund :
    let next := applyEvent (initial 1000)
      (eventFor (initial 1000) successfulRefundRequest .processed)
    Reachable next ∧
      next.refunded = 600 ∧
      next.processed = [successfulRefundRequest] ∧
      next.declined = [] := by
  have hnext : applyEvent (initial 1000)
      (eventFor (initial 1000) successfulRefundRequest .processed) =
      (submit (initial 1000) successfulRefundRequest .processed).state :=
    eventFor_applyEvent_eq_submit (initial 1000) successfulRefundRequest .processed
  refine ⟨?_, ?_, ?_, ?_⟩
  · rw [hnext]
    exact Reachable.step (initial 1000) successfulRefundRequest .processed
      (Reachable.initial 1000 (by omega))
  · simp [applyEvent, eventFor, initial, hasProcessedId, successfulRefundRequest]
  · simp [applyEvent, eventFor, initial, hasProcessedId, successfulRefundRequest]
  · simp [applyEvent, eventFor, initial, hasProcessedId, successfulRefundRequest]

/-- Deliberately broken transition used to demonstrate that a failing
preservation obligation is rejected: processed refunds are recorded but the
running counter is not incremented. -/
def submitMutant (s : RefundState) (request : RefundRequest)
    (outcome : Outcome) : StepOutcome :=
  let result := submit s request outcome
  match result.kind with
  | .processed => { result with state := { result.state with refunded := s.refunded } }
  | _ => result

theorem submitMutant_violates_running_total :
    (submitMutant (initial 1000) successfulRefundRequest .processed).state.refunded ≠
      sumProcessed (submitMutant (initial 1000) successfulRefundRequest .processed).state.processed := by
  decide

end Formal.Refund
