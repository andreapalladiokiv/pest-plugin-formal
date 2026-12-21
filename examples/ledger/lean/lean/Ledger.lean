/-!
Explicit Lean model of a simple double-entry ledger.

The PHP classes in `src/` are native, hand-written domain code; this model is
written separately (automatic PHP source translation is no-go in ADR 0001).
It proves the accounting invariant (posting preserves the zero-sum balance) and
that replaying a suffix after snapshot restoration equals replaying the full
stream.
-/
namespace Ledger

structure State where
  cash : Int
  receivable : Int
  revenue : Int
  deriving DecidableEq, BEq, Repr

def State.total (s : State) : Int :=
  s.cash + s.receivable + s.revenue

/-- A sale debits cash and credits revenue by the same amount. -/
def postSale (s : State) (amount : Int) : State :=
  { s with cash := s.cash + amount, revenue := s.revenue - amount }

theorem postSale_total (s : State) (amount : Int) :
    (postSale s amount).total = s.total := by
  simp [postSale, State.total]
  omega

def replay (s : State) (amounts : List Int) : State :=
  amounts.foldl postSale s

theorem replay_total (s : State) (amounts : List Int) :
    (replay s amounts).total = s.total := by
  induction amounts generalizing s with
  | nil => simp [replay]
  | cons a rest ih =>
      change (replay (postSale s a) rest).total = s.total
      rw [ih (postSale s a), postSale_total]

def snapshot (s : State) : State := s

def restore (s : State) : State := s

def replaySplit (s : State) (pre suf : List Int) : State :=
  replay (restore (snapshot (replay s pre))) suf

theorem replaySplit_eq_full (s : State) (pre suf : List Int) :
    replaySplit s pre suf = replay s (pre ++ suf) := by
  simp [replaySplit, snapshot, restore, replay, List.foldl_append]

end Ledger
