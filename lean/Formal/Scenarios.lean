/-
Deterministic scenario exporter for the refund model.

Usage:
  lake env lean --run lean/Formal/Scenarios.lean <seed> [steps]

All model integer fields (ids, amounts, captured/refunded totals) are emitted as
decimal JSON strings so large integers remain lossless. Step indices and schema
version are small JSON numbers.
-/
import Formal.Refund
import Lean

open Formal.Refund

namespace Formal.Refund.Scenarios

def maxSeed : Nat := 9223372036854775807
def maxSteps : Nat := 64
def defaultSteps : Nat := 8
def seededCapturedMin : Nat := 1000
def seededCapturedMax : Nat := 10000

def jsonInt (n : Int) : Lean.Json := Lean.Json.str (toString n)

def jsonNat (n : Nat) : Lean.Json := Lean.Json.str (toString n)

def requestJson (request : RefundRequest) : Lean.Json :=
  Lean.Json.mkObj [
    ("id", jsonInt request.id),
    ("amount", jsonInt request.amount)
  ]

def recordsJson (records : List RefundRequest) : Lean.Json :=
  Lean.Json.arr (records.map requestJson).toArray

def stateJson (state : RefundState) : Lean.Json :=
  Lean.Json.mkObj [
    ("captured", jsonInt state.captured),
    ("refunded", jsonInt state.refunded),
    ("processed", recordsJson state.processed),
    ("declined", recordsJson state.declined)
  ]

def outcomeName : Outcome → String
  | .processed => "processed"
  | .declined => "declined"
  | .missing => "missing"

def kindName : StepKind → String
  | .processed => "processed"
  | .declinedDuplicate => "declinedDuplicate"
  | .declinedInvalidAmount => "declinedInvalidAmount"
  | .declinedExceedsCap => "declinedExceedsCap"
  | .declinedByGateway => "declinedByGateway"
  | .missingOutcome => "missingOutcome"

def stepsJson (state : RefundState) (index : Nat)
    (inputs : List (RefundRequest × Outcome)) : List Lean.Json :=
  match inputs with
  | [] => []
  | (request, outcome) :: rest =>
      let result := submit state request outcome
      let step := Lean.Json.mkObj [
        ("index", Lean.Json.num (Int.ofNat index)),
        ("request", requestJson request),
        ("outcome", Lean.Json.str (outcomeName outcome)),
        ("expectedKind", Lean.Json.str (kindName result.kind)),
        ("expectedState", stateJson result.state)
      ]
      step :: stepsJson result.state (index + 1) rest

def scenarioJson (name : String) (captured : Int)
    (inputs : List (RefundRequest × Outcome)) : Lean.Json :=
  Lean.Json.mkObj [
    ("name", Lean.Json.str name),
    ("initialState", stateJson (initial captured)),
    ("steps", Lean.Json.arr (stepsJson (initial captured) 0 inputs).toArray)
  ]

def req (id amount : Int) : RefundRequest := { id := id, amount := amount }

def exactBalanceScenario : Lean.Json :=
  scenarioJson "exact-balance" 1000 [
    (req 1 600, .processed),
    (req 2 400, .processed)
  ]

def oneOverScenario : Lean.Json :=
  scenarioJson "one-over" 1000 [
    (req 1 600, .processed),
    (req 2 401, .processed),
    (req 3 400, .processed)
  ]

def duplicateIdScenario : Lean.Json :=
  scenarioJson "duplicate-id" 1000 [
    (req 7 250, .processed),
    (req 7 250, .processed)
  ]

def declineScenario : Lean.Json :=
  scenarioJson "decline" 1000 [
    (req 9 300, .declined),
    (req 9 300, .processed)
  ]

def retryAfterMissingScenario : Lean.Json :=
  scenarioJson "retry-after-missing" 1000 [
    (req 11 100, .missing),
    (req 11 100, .processed)
  ]

def invalidAmountScenario : Lean.Json :=
  scenarioJson "invalid-amount" 1000 [
    (req 12 0, .processed),
    (req 13 (-5), .processed)
  ]

def largeIntegersScenario : Lean.Json :=
  scenarioJson "large-integers" 9007199254740993 [
    (req 9007199254740995 9007199254740992, .processed),
    (req 9007199254740996 2, .processed)
  ]

structure Rng where
  state : UInt64

def Rng.next (rng : Rng) : Rng × UInt64 :=
  let nextState := rng.state * 6364136223846793005 + 1442695040888963407
  ({ state := nextState }, nextState)

def Rng.bounded (rng : Rng) (bound : Nat) : Rng × Nat :=
  let (nextRng, value) := rng.next
  (nextRng, value.toNat % bound)

def outcomeAt (value : Nat) : Outcome :=
  if value = 0 then .processed
  else if value = 1 then .declined
  else .missing

def seededSteps (rng : Rng) (fuel : Nat) (state : RefundState)
    : List (RefundRequest × Outcome) :=
  match fuel with
  | 0 => []
  | fuel + 1 =>
      let (r1, idValue) := rng.bounded 8
      let requestId : Int := Int.ofNat (idValue + 1)
      let (r2, amountKind) := r1.bounded 6
      let (r3, amountRandom) := r2.bounded 1000
      let remaining : Int := state.captured - state.refunded
      let amount : Int :=
        if amountKind = 0 then 0
        else if amountKind = 1 then remaining
        else if amountKind = 2 then remaining + 1
        else if amountKind = 3 then
          if remaining <= 0 then 1
          else Int.ofNat (amountRandom % remaining.toNat + 1)
        else if amountKind = 4 then remaining / 2 + 1
        else -3
      let (r4, outcomeValue) := r3.bounded 3
      let outcome := outcomeAt outcomeValue
      let request : RefundRequest := { id := requestId, amount := amount }
      let nextState := (submit state request outcome).state
      (request, outcome) :: seededSteps r4 fuel nextState

def seededScenario (seed : Nat) (steps : Nat) : Lean.Json :=
  let rng : Rng := { state := UInt64.ofNat seed }
  let (r0, capturedOffset) := rng.bounded (seededCapturedMax - seededCapturedMin + 1)
  let captured : Int := Int.ofNat (seededCapturedMin + capturedOffset)
  let (r1, _) := r0.bounded 1
  let inputs := seededSteps r1 steps (initial captured)
  scenarioJson s!"seeded-{seed}" captured inputs

def boundsJson : Lean.Json :=
  Lean.Json.mkObj [
    ("maxSeed", jsonNat maxSeed),
    ("maxSteps", Lean.Json.num (Int.ofNat maxSteps)),
    ("seededCapturedMin", Lean.Json.num (Int.ofNat seededCapturedMin)),
    ("seededCapturedMax", Lean.Json.num (Int.ofNat seededCapturedMax)),
    ("seededIdMin", Lean.Json.num 1),
    ("seededIdMax", Lean.Json.num 8)
  ]

def fixtureJson (seed : Nat) (steps : Nat) : Lean.Json :=
  let scenarios : List Lean.Json := [
    exactBalanceScenario,
    oneOverScenario,
    duplicateIdScenario,
    declineScenario,
    retryAfterMissingScenario,
    invalidAmountScenario,
    largeIntegersScenario,
    seededScenario seed steps
  ]
  Lean.Json.mkObj [
    ("format", Lean.Json.str "pest-formal-refund-scenarios"),
    ("version", Lean.Json.num 1),
    ("seed", jsonNat seed),
    ("bounds", boundsJson),
    ("scenarios", Lean.Json.arr scenarios.toArray)
  ]

def parseNatArg (label : String) (value : String) : IO Nat := do
  match value.toNat? with
  | some parsed => pure parsed
  | none => throw (IO.userError s!"invalid {label}: {value}")

end Formal.Refund.Scenarios

open Formal.Refund.Scenarios

def main (args : List String) : IO Unit := do
  let (seedArg, stepsArg) ← match args with
    | [seed] => pure (seed, toString defaultSteps)
    | [seed, steps] => pure (seed, steps)
    | _ => throw (IO.userError "usage: lean --run lean/Formal/Scenarios.lean <seed> [steps]")
  let seed ← parseNatArg "seed" seedArg
  let steps ← parseNatArg "steps" stepsArg
  if seed > maxSeed then
    throw (IO.userError s!"seed out of bounds (0..{maxSeed}): {seed}")
  if steps < 1 || steps > maxSteps then
    throw (IO.userError s!"steps out of bounds (1..{maxSteps}): {steps}")
  IO.println (fixtureJson seed steps).compress
