/-
Replay, snapshot and optimized accounting equivalence for the refund model.

Three reconstruction paths are related for every history:
1. live/replay from the initial captured amount;
2. restore a snapshot taken after an arbitrary prefix, then replay the suffix;
3. an optimized journal that maintains the running counter incrementally.

Valid-stream assumptions are stated in docs/stateful.md: `captured >= 0`,
finite histories, a controlled outcome for every request, and no native PHP
integer overflow when the same history is executed by the PHP adapter. The
Lean theorems below are over unbounded `Int` and need no overflow assumption.
-/
import Formal.Stateful

namespace Formal.Refund

structure RefundSnapshot where
  captured : Int
  refunded : Int
  processed : List RefundRequest
  declined : List RefundRequest
  deriving Repr, DecidableEq, BEq

def snapshotOf (s : RefundState) : RefundSnapshot :=
  { captured := s.captured,
    refunded := s.refunded,
    processed := s.processed,
    declined := s.declined }

def restoreSnapshot (snapshot : RefundSnapshot) : RefundState :=
  { captured := snapshot.captured,
    refunded := snapshot.refunded,
    processed := snapshot.processed,
    declined := snapshot.declined }

theorem restoreSnapshot_snapshotOf (s : RefundState) :
    restoreSnapshot (snapshotOf s) = s := by
  cases s
  rfl

def replayFromSnapshot (snapshot : RefundSnapshot)
    (history : List (RefundRequest × Outcome)) : RefundState :=
  liveHistory (restoreSnapshot snapshot) history

/-- Full replay of a concatenated history is suffix replay from the prefix
state. -/
theorem replayHistory_append (captured : Int)
    (pre suffix : List (RefundRequest × Outcome)) :
    replayHistory captured (pre ++ suffix) =
      liveHistory (replayHistory captured pre) suffix := by
  unfold replayHistory
  rw [List.foldl_append]
  exact foldl_liveStep_eq_liveHistory
    (pre.foldl (fun s input => liveStep s input) (initial captured)) suffix

/-- Snapshot restoration followed by suffix replay agrees with full replay for
every split of every history. -/
theorem snapshot_replay_agrees (captured : Int)
    (pre suffix : List (RefundRequest × Outcome)) :
    replayFromSnapshot (snapshotOf (replayHistory captured pre)) suffix =
      replayHistory captured (pre ++ suffix) := by
  unfold replayFromSnapshot
  rw [restoreSnapshot_snapshotOf, replayHistory_append]

theorem snapshot_restores_prefix (captured : Int)
    (pre : List (RefundRequest × Outcome)) :
    restoreSnapshot (snapshotOf (replayHistory captured pre)) =
      replayHistory captured pre :=
  restoreSnapshot_snapshotOf _

/-- Optimized accounting journal: processed/declined records plus an explicit
incrementally maintained running counter. -/
structure RefundJournal where
  captured : Int
  runningTotal : Int
  processed : List RefundRequest
  declined : List RefundRequest
  deriving Repr, DecidableEq, BEq

def initialJournal (captured : Int) : RefundJournal :=
  { captured := captured,
    runningTotal := 0,
    processed := [],
    declined := [] }

def journalOf (s : RefundState) : RefundJournal :=
  { captured := s.captured,
    runningTotal := s.refunded,
    processed := s.processed,
    declined := s.declined }

def restoreJournal (journal : RefundJournal) : RefundState :=
  { captured := journal.captured,
    refunded := journal.runningTotal,
    processed := journal.processed,
    declined := journal.declined }

def journalEvent (journal : RefundJournal) (event : RefundEvent) : RefundJournal :=
  match event with
  | .processed request =>
      { journal with
        runningTotal := journal.runningTotal + request.amount
        processed := journal.processed ++ [request] }
  | .declinedByGateway request =>
      { journal with declined := journal.declined ++ [request] }
  | .declinedDuplicate _ => journal
  | .declinedInvalidAmount _ => journal
  | .declinedExceedsCap _ => journal
  | .missingOutcome _ => journal

theorem restoreJournal_journalEvent (journal : RefundJournal) (event : RefundEvent) :
    restoreJournal (journalEvent journal event) =
      applyEvent (restoreJournal journal) event := by
  cases event <;> rfl

def optimizedHistory (captured : Int)
    (history : List (RefundRequest × Outcome)) : RefundJournal :=
  history.foldl
    (fun journal input =>
      journalEvent journal (eventFor (restoreJournal journal) input.1 input.2))
    (initialJournal captured)

theorem foldl_journal_eq_live (history : List (RefundRequest × Outcome))
    (journal : RefundJournal) (state : RefundState)
    (h : restoreJournal journal = state) :
    restoreJournal (history.foldl
      (fun journal input =>
        journalEvent journal (eventFor (restoreJournal journal) input.1 input.2))
      journal) =
      history.foldl (fun state input => liveStep state input) state := by
  induction history generalizing journal state with
  | nil => simpa using h
  | cons input rest ih =>
      simp only [List.foldl_cons]
      have hstep :
          restoreJournal (journalEvent journal
            (eventFor (restoreJournal journal) input.1 input.2)) =
            liveStep state input := by
        rw [restoreJournal_journalEvent, h, liveStep, eventFor_applyEvent_eq_submit]
      exact ih
        (journalEvent journal (eventFor (restoreJournal journal) input.1 input.2))
        (liveStep state input)
        hstep

/-- Optimized journal replay reconstructs the same observable state as full
replay. -/
theorem optimized_journal_agrees (captured : Int)
    (history : List (RefundRequest × Outcome)) :
    restoreJournal (optimizedHistory captured history) =
      replayHistory captured history := by
  unfold optimizedHistory replayHistory
  exact foldl_journal_eq_live history (initialJournal captured) (initial captured) rfl

/-- The optimized running counter equals the sum of its processed refunds for
every history started from a valid captured amount. -/
theorem optimized_running_total_eq_sum (captured : Int)
    (history : List (RefundRequest × Outcome)) (hc : 0 ≤ captured) :
    (optimizedHistory captured history).runningTotal =
      sumProcessed (optimizedHistory captured history).processed := by
  have hstate := optimized_journal_agrees captured history
  have hreachable : Reachable (restoreJournal (optimizedHistory captured history)) := by
    rw [hstate, replay_history_equals_live_history]
    exact liveHistory_reachable (initial captured) history (Reachable.initial captured hc)
  exact reachable_running_total_eq_sum _ hreachable

def mixedRequest1 : RefundRequest := { id := 1, amount := 600 }
def mixedRequestDuplicate : RefundRequest := { id := 1, amount := 600 }
def mixedRequestDeclined : RefundRequest := { id := 2, amount := 100 }
def mixedRequestMissing : RefundRequest := { id := 3, amount := 50 }
def mixedRequestRetry : RefundRequest := { id := 3, amount := 50 }
def mixedRequestOverCap : RefundRequest := { id := 4, amount := 351 }

def mixedPrefix : List (RefundRequest × Outcome) :=
  [ (mixedRequest1, .processed),
    (mixedRequestDuplicate, .processed),
    (mixedRequestDeclined, .declined) ]

def mixedSuffix : List (RefundRequest × Outcome) :=
  [ (mixedRequestMissing, .missing),
    (mixedRequestRetry, .processed),
    (mixedRequestOverCap, .processed) ]

def mixedHistory : List (RefundRequest × Outcome) := mixedPrefix ++ mixedSuffix

/-- Concrete stream containing duplicate IDs, a gateway decline, a missing
outcome retry and an over-cap decline; all three reconstruction paths agree. -/
theorem mixed_outcomes_paths_agree :
    replayFromSnapshot (snapshotOf (replayHistory 1000 mixedPrefix)) mixedSuffix =
        replayHistory 1000 mixedHistory ∧
      restoreJournal (optimizedHistory 1000 mixedHistory) =
        replayHistory 1000 mixedHistory ∧
      (replayHistory 1000 mixedHistory).refunded = 650 ∧
      (replayHistory 1000 mixedHistory).processed.length = 2 ∧
      (replayHistory 1000 mixedHistory).declined.length = 1 := by
  decide

end Formal.Refund
