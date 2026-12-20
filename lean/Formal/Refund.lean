/-
Self-contained refund model used for formal accounting proofs and scenario
generation. Amounts are unbounded mathematical integers.

Controlled outcome of a valid request:
* `.processed` — the gateway accepted the refund;
* `.declined` — the gateway declined the refund;
* `.missing` — no outcome was received (the request is not recorded, so the
  same id may be retried later).

Validation happens before an outcome is applied, in this order:
1. an id already in `processed` is declined as a duplicate;
2. an amount `<= 0` is declined as invalid;
3. `refunded + amount > captured` is declined as exceeding the cap;
4. otherwise the controlled outcome determines the transition.
-/
namespace Formal.Refund

inductive Outcome where
  | processed
  | declined
  | missing
  deriving Repr, DecidableEq, BEq

structure RefundRequest where
  id : Int
  amount : Int
  deriving Repr, DecidableEq, BEq

structure RefundState where
  captured : Int
  refunded : Int
  processed : List RefundRequest
  declined : List RefundRequest
  deriving Repr, DecidableEq, BEq

inductive StepKind where
  | processed
  | declinedDuplicate
  | declinedInvalidAmount
  | declinedExceedsCap
  | declinedByGateway
  | missingOutcome
  deriving Repr, DecidableEq, BEq

structure StepOutcome where
  kind : StepKind
  state : RefundState
  deriving Repr, DecidableEq, BEq

def initial (captured : Int) : RefundState :=
  { captured := captured, refunded := 0, processed := [], declined := [] }

def hasProcessedId (s : RefundState) (id : Int) : Bool :=
  s.processed.any (fun request => request.id == id)

def sumProcessed (records : List RefundRequest) : Int :=
  records.foldl (fun total request => total + request.amount) 0

def submit (s : RefundState) (request : RefundRequest) (outcome : Outcome) : StepOutcome :=
  if hasProcessedId s request.id then
    { kind := .declinedDuplicate, state := s }
  else if request.amount <= 0 then
    { kind := .declinedInvalidAmount, state := s }
  else if s.refunded + request.amount > s.captured then
    { kind := .declinedExceedsCap, state := s }
  else
    match outcome with
    | .missing =>
        { kind := .missingOutcome, state := s }
    | .declined =>
        { kind := .declinedByGateway,
          state := { s with declined := s.declined ++ [request] } }
    | .processed =>
        { kind := .processed,
          state := { s with
            refunded := s.refunded + request.amount
            processed := s.processed ++ [request] } }

def liveStep (s : RefundState) (input : RefundRequest × Outcome) : RefundState :=
  (submit s input.1 input.2).state

def liveHistory (s : RefundState) : List (RefundRequest × Outcome) → RefundState
  | [] => s
  | input :: rest => liveHistory (liveStep s input) rest

def replayHistory (captured : Int) (history : List (RefundRequest × Outcome)) : RefundState :=
  history.foldl (fun s input => liveStep s input) (initial captured)

def runHistory (captured : Int) (history : List (RefundRequest × Outcome)) : RefundState :=
  liveHistory (initial captured) history

/-- States obtainable from a valid initial captured amount by any sequence of
requests and controlled outcomes. -/
inductive Reachable : RefundState → Prop
  | initial (captured : Int) (h : 0 ≤ captured) : Reachable (initial captured)
  | step (s : RefundState) (request : RefundRequest) (outcome : Outcome) :
      Reachable s → Reachable (submit s request outcome).state

theorem sumProcessed_append (records : List RefundRequest) (request : RefundRequest) :
    sumProcessed (records ++ [request]) = sumProcessed records + request.amount := by
  simp [sumProcessed, List.foldl_append]

theorem submit_refunded_eq_sum (s : RefundState) (request : RefundRequest) (outcome : Outcome)
    (h : s.refunded = sumProcessed s.processed) :
    (submit s request outcome).state.refunded =
      sumProcessed (submit s request outcome).state.processed := by
  unfold submit
  split
  · exact h
  · split
    · exact h
    · split
      · exact h
      · cases outcome with
        | missing => exact h
        | declined => exact h
        | processed =>
            simp only [sumProcessed_append]
            rw [h]

theorem submit_preserves_cap (s : RefundState) (request : RefundRequest) (outcome : Outcome)
    (h : 0 ≤ s.refunded ∧ s.refunded ≤ s.captured) :
    0 ≤ (submit s request outcome).state.refunded ∧
      (submit s request outcome).state.refunded ≤ (submit s request outcome).state.captured := by
  unfold submit
  split
  · exact h
  · split
    · exact h
    · split
      · exact h
      · cases outcome with
        | missing => exact h
        | declined => exact h
        | processed =>
            simp only
            constructor
            · omega
            · omega

theorem reachable_cap (s : RefundState) (h : Reachable s) :
    0 ≤ s.refunded ∧ s.refunded ≤ s.captured := by
  induction h with
  | initial captured hc =>
      simp [initial]
      omega
  | step state request outcome _ ih =>
      exact submit_preserves_cap state request outcome ih

theorem reachable_running_total_eq_sum (s : RefundState) (h : Reachable s) :
    s.refunded = sumProcessed s.processed := by
  induction h with
  | initial captured hc =>
      simp [initial, sumProcessed]
  | step state request outcome _ ih =>
      exact submit_refunded_eq_sum state request outcome ih

theorem duplicate_id_is_declined (s : RefundState) (request : RefundRequest) (outcome : Outcome)
    (hdup : hasProcessedId s request.id = true) :
    (submit s request outcome).kind = .declinedDuplicate ∧
      (submit s request outcome).state = s := by
  simp [submit, hdup]

theorem invalid_amount_is_declined (s : RefundState) (request : RefundRequest) (outcome : Outcome)
    (hdup : hasProcessedId s request.id = false) (hamount : request.amount ≤ 0) :
    (submit s request outcome).kind = .declinedInvalidAmount ∧
      (submit s request outcome).state = s := by
  simp [submit, hdup, hamount]

theorem over_cap_is_declined (s : RefundState) (request : RefundRequest) (outcome : Outcome)
    (hdup : hasProcessedId s request.id = false) (hpositive : ¬ request.amount ≤ 0)
    (hover : s.refunded + request.amount > s.captured) :
    (submit s request outcome).kind = .declinedExceedsCap ∧
      (submit s request outcome).state = s := by
  have hpos : (request.amount <= 0) = false := by
    simp [hpositive]
  simp [submit, hdup, hpos, hover]

theorem missing_outcome_leaves_state (s : RefundState) (request : RefundRequest)
    (hdup : hasProcessedId s request.id = false) (hpositive : ¬ request.amount ≤ 0)
    (hcap : ¬ s.refunded + request.amount > s.captured) :
    (submit s request .missing).kind = .missingOutcome ∧
      (submit s request .missing).state = s := by
  have hpos : (request.amount <= 0) = false := by simp [hpositive]
  have hcap' : (s.refunded + request.amount > s.captured) = false := by simp [hcap]
  simp [submit, hdup, hpos, hcap']

theorem gateway_decline_preserves_totals (s : RefundState) (request : RefundRequest)
    (hdup : hasProcessedId s request.id = false) (hpositive : ¬ request.amount ≤ 0)
    (hcap : ¬ s.refunded + request.amount > s.captured) :
    (submit s request .declined).kind = .declinedByGateway ∧
      (submit s request .declined).state.refunded = s.refunded ∧
      (submit s request .declined).state.processed = s.processed ∧
      (submit s request .declined).state.declined = s.declined ++ [request] := by
  have hpos : (request.amount <= 0) = false := by simp [hpositive]
  have hcap' : (s.refunded + request.amount > s.captured) = false := by simp [hcap]
  simp [submit, hdup, hpos, hcap']

def fullRefundRequest : RefundRequest := { id := 1, amount := 100 }

def fullRefundExample : StepOutcome :=
  submit (initial 100) fullRefundRequest .processed

theorem full_refund_reachable :
    Reachable fullRefundExample.state ∧
      fullRefundExample.kind = .processed ∧
      fullRefundExample.state.refunded = fullRefundExample.state.captured := by
  refine ⟨?_, ?_, ?_⟩
  · unfold fullRefundExample
    exact Reachable.step (initial 100) fullRefundRequest .processed
      (Reachable.initial 100 (by omega))
  · decide
  · decide

def declinedRefundExample : StepOutcome :=
  submit (initial 100) fullRefundRequest .declined

theorem declined_refund_reachable :
    Reachable declinedRefundExample.state ∧
      declinedRefundExample.kind = .declinedByGateway ∧
      declinedRefundExample.state.refunded = 0 ∧
      declinedRefundExample.state.declined = [fullRefundRequest] := by
  refine ⟨?_, ?_, ?_, ?_⟩
  · unfold declinedRefundExample
    exact Reachable.step (initial 100) fullRefundRequest .declined
      (Reachable.initial 100 (by omega))
  · decide
  · decide
  · decide

theorem liveHistory_reachable (s : RefundState) (history : List (RefundRequest × Outcome))
    (h : Reachable s) : Reachable (liveHistory s history) := by
  induction history generalizing s with
  | nil => exact h
  | cons input rest ih =>
      simp only [liveHistory]
      exact ih (liveStep s input) (Reachable.step s input.1 input.2 h)

theorem foldl_liveStep_eq_liveHistory (s : RefundState)
    (history : List (RefundRequest × Outcome)) :
    history.foldl (fun st input => liveStep st input) s = liveHistory s history := by
  induction history generalizing s with
  | nil => rfl
  | cons input rest ih =>
      simp only [List.foldl_cons]
      exact ih (liveStep s input)

theorem replay_history_equals_live_history (captured : Int)
    (history : List (RefundRequest × Outcome)) :
    replayHistory captured history = liveHistory (initial captured) history := by
  unfold replayHistory
  exact foldl_liveStep_eq_liveHistory (initial captured) history

theorem replay_agrees_with_live_accounting (captured : Int)
    (history : List (RefundRequest × Outcome)) (hc : 0 ≤ captured) :
    replayHistory captured history = liveHistory (initial captured) history ∧
      (replayHistory captured history).refunded =
        sumProcessed (replayHistory captured history).processed := by
  constructor
  · exact replay_history_equals_live_history captured history
  · have hreachable : Reachable (replayHistory captured history) := by
      rw [replay_history_equals_live_history]
      exact liveHistory_reachable (initial captured) history (Reachable.initial captured hc)
    exact reachable_running_total_eq_sum _ hreachable

end Formal.Refund
