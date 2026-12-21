/-!
Explicit Lean model of the stateful ledger transition system.

This mirrors the PHP `LedgerMachine` transitions: a command is declined unless
the id is unseen and positive, the amount is positive and source/destination
accounts differ; a posted command appends one balanced transaction and updates
the per-currency account balances.
-/
namespace Formal.LedgerStateful

inductive LedgerCurrency where
  | usd
  | eur
  deriving DecidableEq, BEq, Repr

inductive LedgerAccount where
  | cash
  | receivable
  | revenue
  | suspense
  deriving DecidableEq, BEq, Repr

structure LedgerTx where
  id : Int
  source : LedgerAccount
  destination : LedgerAccount
  amount : Int
  currency : LedgerCurrency
  deriving DecidableEq, BEq, Repr

/-- Signed balance delta contributed by one transaction to a currency/account. -/
def txDelta (tx : LedgerTx) (currency : LedgerCurrency) (account : LedgerAccount) : Int :=
  (if currency = tx.currency ∧ account = tx.destination then tx.amount else 0) -
  (if currency = tx.currency ∧ account = tx.source then tx.amount else 0)

/-- Journal-derived balances: fold all posted transactions per currency/account. -/
def sumJournal (txs : List LedgerTx) (currency : LedgerCurrency) (account : LedgerAccount) : Int :=
  txs.foldl (fun total tx => total + txDelta tx currency account) 0

structure LedgerState where
  transactions : List LedgerTx
  ids : List Int
  balances : LedgerCurrency → LedgerAccount → Int

def initial : LedgerState :=
  { transactions := [],
    ids := [],
    balances := fun _ _ => 0 }

def LedgerState.currencyTotal (s : LedgerState) (currency : LedgerCurrency) : Int :=
  s.balances currency .cash + s.balances currency .receivable +
    s.balances currency .revenue + s.balances currency .suspense

def LedgerState.withTx (s : LedgerState) (tx : LedgerTx) : LedgerState :=
  { transactions := s.transactions ++ [tx],
    ids := s.ids ++ [tx.id],
    balances := fun currency account => s.balances currency account + txDelta tx currency account }

structure LedgerCommand where
  id : Int
  source : LedgerAccount
  destination : LedgerAccount
  amount : Int
  currency : LedgerCurrency

inductive LedgerEvent where
  | posted (tx : LedgerTx)
  | declined

def eventFor (s : LedgerState) (command : LedgerCommand) : LedgerEvent :=
  if command.id <= 0 then .declined
  else if command.id ∈ s.ids then .declined
  else if command.amount <= 0 then .declined
  else if command.source = command.destination then .declined
  else .posted
    { id := command.id
      source := command.source
      destination := command.destination
      amount := command.amount
      currency := command.currency }

def applyEvent (s : LedgerState) : LedgerEvent → LedgerState
  | .posted tx => s.withTx tx
  | .declined => s

/-- One transaction moves the same amount between two accounts of one currency,
so the sum across all accounts of every currency is unchanged. -/
theorem txDelta_sum_zero (tx : LedgerTx) (currency : LedgerCurrency) :
    txDelta tx currency .cash + txDelta tx currency .receivable +
      txDelta tx currency .revenue + txDelta tx currency .suspense = 0 := by
  rcases tx with ⟨id, source, destination, amount, txCurrency⟩
  cases source <;> cases destination <;> cases txCurrency <;> cases currency <;>
    simp [txDelta] <;> omega

theorem currencyTotal_withTx (s : LedgerState) (tx : LedgerTx) (currency : LedgerCurrency) :
    (s.withTx tx).currencyTotal currency = s.currencyTotal currency := by
  have hdelta := txDelta_sum_zero tx currency
  simp only [LedgerState.currencyTotal, LedgerState.withTx]
  omega

theorem eventFor_applyEvent_zero_sum (s : LedgerState) (command : LedgerCommand)
    (h : s.currencyTotal .usd = 0 ∧ s.currencyTotal .eur = 0) :
    (applyEvent s (eventFor s command)).currencyTotal .usd = 0 ∧
      (applyEvent s (eventFor s command)).currencyTotal .eur = 0 := by
  unfold eventFor applyEvent
  split <;> simp_all [currencyTotal_withTx]

theorem nodup_append_single {ids : List Int} {id : Int}
    (h : ids.Nodup) (hmem : id ∉ ids) : (ids ++ [id]).Nodup := by
  induction ids with
  | nil => simp
  | cons head tail ih =>
      rw [List.nodup_cons] at h
      rw [List.cons_append, List.nodup_cons]
      constructor
      · intro hmemHead
        rw [List.mem_append, List.mem_singleton] at hmemHead
        cases hmemHead with
        | inl hinTail => exact h.1 hinTail
        | inr heq => exact hmem (by simp [heq])
      · apply ih h.2
        intro hin
        exact hmem (List.mem_cons_of_mem head hin)

theorem eventFor_applyEvent_ids_nodup (s : LedgerState) (command : LedgerCommand)
    (h : s.ids.Nodup) :
    (applyEvent s (eventFor s command)).ids.Nodup := by
  unfold eventFor
  split
  · simpa [applyEvent] using h
  · rename_i h1
    split
    · simpa [applyEvent] using h
    · rename_i h2
      split
      · simpa [applyEvent] using h
      · rename_i h3
        split
        · simpa [applyEvent] using h
        · rename_i h4
          simp only [applyEvent, LedgerState.withTx]
          exact nodup_append_single h h2

theorem sumJournal_append_single (txs : List LedgerTx) (tx : LedgerTx) (currency : LedgerCurrency)
    (account : LedgerAccount) :
    sumJournal (txs ++ [tx]) currency account =
      sumJournal txs currency account + txDelta tx currency account := by
  simp [sumJournal, List.foldl_append]

theorem eventFor_applyEvent_journal (s : LedgerState) (command : LedgerCommand)
    (h : ∀ (currency : LedgerCurrency) (account : LedgerAccount),
      s.balances currency account = sumJournal s.transactions currency account) :
    ∀ (currency : LedgerCurrency) (account : LedgerAccount),
      (applyEvent s (eventFor s command)).balances currency account =
        sumJournal (applyEvent s (eventFor s command)).transactions currency account := by
  unfold eventFor
  split
  · simpa [applyEvent] using h
  · rename_i h1
    split
    · simpa [applyEvent] using h
    · rename_i h2
      split
      · simpa [applyEvent] using h
      · rename_i h3
        split
        · simpa [applyEvent] using h
        · rename_i h4
          intro currency account
          simp [applyEvent, LedgerState.withTx, sumJournal_append_single, h]

end Formal.LedgerStateful
