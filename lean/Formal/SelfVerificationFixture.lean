/-
Deterministic exporter of self-verification conformance samples.

Usage:
  lake env lean --run lean/Formal/SelfVerificationFixture.lean

Expected values are computed by the formal models in `Formal.SelfVerification`.
The PHP conformance runner independently builds samples from the emitted ASTs,
runs the actual PHP translator/semantics/reporter and compares sampled results.
These sampled checks are separate from the universally quantified Lean proofs.
-/
import Formal.SelfVerification
import Lean

open Formal.SelfVerification

namespace Formal.SelfVerification.Fixture

structure BindingSpec where
  name : String
  jsonType : String
  leanType : String

structure SampleAssignment where
  name : String
  ints : List (String × Int)
  bools : List (String × Bool)

structure ReportSample where
  name : String
  request : Request
  evidence : Evidence

def compareName : CompareOp → String
  | .lt => "lt"
  | .le => "le"
  | .gt => "gt"
  | .ge => "ge"
  | .eq => "eq"
  | .ne => "ne"

def statusName : EvidenceStatus → String
  | .complete => "complete"
  | .incomplete => "incomplete"
  | .timeout => "timeout"
  | .searchOnly => "search_only"

def reportStatusName : ReportStatus → String
  | .proven => "proven"
  | .refuted => "refuted"
  | .timeout => "timeout"
  | .unknown => "unknown"
  | .unsupported => "unsupported"
  | .invalidSpecification => "invalid_specification"

def searchOutcomeName : SearchOutcome → String
  | .unknown => "unknown"
  | .refuted => "refuted"
  | .timeout => "timeout"
  | .invalidSpecification => "invalid_specification"

def intExprToJson : IntExpr → Lean.Json
  | .lit value =>
      Lean.Json.mkObj [("kind", Lean.Json.str "int_lit"), ("value", Lean.Json.str (toString value))]
  | .var name =>
      Lean.Json.mkObj [("kind", Lean.Json.str "int_var"), ("name", Lean.Json.str name)]
  | .add left right =>
      Lean.Json.mkObj [
        ("kind", Lean.Json.str "int_add"),
        ("left", intExprToJson left),
        ("right", intExprToJson right)
      ]
  | .sub left right =>
      Lean.Json.mkObj [
        ("kind", Lean.Json.str "int_sub"),
        ("left", intExprToJson left),
        ("right", intExprToJson right)
      ]

def boolExprToJson : BoolExpr → Lean.Json
  | .lit value =>
      Lean.Json.mkObj [("kind", Lean.Json.str "bool_lit"), ("value", Lean.Json.bool value)]
  | .boolVar name =>
      Lean.Json.mkObj [("kind", Lean.Json.str "bool_var"), ("name", Lean.Json.str name)]
  | .compare op left right =>
      Lean.Json.mkObj [
        ("kind", Lean.Json.str "compare"),
        ("op", Lean.Json.str (compareName op)),
        ("left", intExprToJson left),
        ("right", intExprToJson right)
      ]
  | .and left right =>
      Lean.Json.mkObj [
        ("kind", Lean.Json.str "and"),
        ("left", boolExprToJson left),
        ("right", boolExprToJson right)
      ]

def isHygienicIdentifierChar (c : Char) : Bool :=
  let n := c.toNat
  n == 95 || (n >= 48 && n <= 57) || (n >= 65 && n <= 90) || (n >= 97 && n <= 122)

/-- Same canonical sanitization as `LeanObligationGenerator::hygienicNames`:
replace characters outside `[A-Za-z0-9_]` with `_`, trim surrounding `_`,
and fall back to `x` when empty. Index prefixes keep distinct bindings unique. -/
def sanitizeHygienicName (name : String) : String :=
  let mapped := name.toList.map (fun c => if isHygienicIdentifierChar c then c else '_')
  let trimmed := (mapped.dropWhile (fun c => c == '_')).reverse.dropWhile (fun c => c == '_')
  let text := String.ofList trimmed.reverse
  if text.isEmpty then "x" else text

def hygienicBinderName (index : Nat) (name : String) : String :=
  s!"v{index}_{sanitizeHygienicName name}"

def hygienicPairsAux : Nat → List BindingSpec → List (String × String)
  | _, [] => []
  | index, binding :: rest =>
      (binding.name, hygienicBinderName index binding.name) :: hygienicPairsAux (index + 1) rest

def hygienicPairs (bindings : List BindingSpec) : List (String × String) :=
  hygienicPairsAux 0 bindings

def renderedBindingsAux : Nat → List BindingSpec → List (String × String × String)
  | _, [] => []
  | index, binding :: rest =>
      (binding.name, hygienicBinderName index binding.name, binding.leanType) ::
        renderedBindingsAux (index + 1) rest

def assignmentOf (sample : SampleAssignment) : Assignment :=
  { ints := fun name =>
      match sample.ints.find? (fun pair => pair.1 == name) with
      | some pair => pair.2
      | none => 0
    bools := fun name =>
      match sample.bools.find? (fun pair => pair.1 == name) with
      | some pair => pair.2
      | none => false }

def valuesJson (sample : SampleAssignment) : Lean.Json :=
  let ints := sample.ints.map (fun pair => (pair.1, Lean.Json.str (toString pair.2)))
  let bools := sample.bools.map (fun pair => (pair.1, Lean.Json.bool pair.2))
  Lean.Json.mkObj (ints ++ bools)

def assignmentJson (assumption conclusion : BoolExpr) (sample : SampleAssignment) : Lean.Json :=
  let environment := assignmentOf sample
  let assumptionValue := evalBool environment assumption
  let conclusionValue := evalBool environment conclusion
  let obligationValue := !assumptionValue || conclusionValue
  Lean.Json.mkObj [
    ("name", Lean.Json.str sample.name),
    ("values", valuesJson sample),
    ("assumption", Lean.Json.bool assumptionValue),
    ("conclusion", Lean.Json.bool conclusionValue),
    ("obligation", Lean.Json.bool obligationValue)
  ]

def translationSampleJson (name : String) (bindings : List BindingSpec)
    (assumption conclusion : BoolExpr) (assignments : List SampleAssignment) : Lean.Json :=
  let proposition := renderProposition (renderedBindingsAux 0 bindings) assumption conclusion
  Lean.Json.mkObj [
    ("name", Lean.Json.str name),
    ("bindings", Lean.Json.arr (bindings.map (fun binding =>
      Lean.Json.mkObj [
        ("name", Lean.Json.str binding.name),
        ("type", Lean.Json.str binding.jsonType)
      ])).toArray),
    ("assumption", boolExprToJson assumption),
    ("conclusion", boolExprToJson conclusion),
    ("expectedProposition", Lean.Json.str proposition),
    ("assignments", Lean.Json.arr (assignments.map (assignmentJson assumption conclusion)).toArray)
  ]

def reportingSampleJson (sample : ReportSample) : Lean.Json :=
  Lean.Json.mkObj [
    ("name", Lean.Json.str sample.name),
    ("request", Lean.Json.mkObj [
      ("declaration", Lean.Json.str sample.request.declaration),
      ("proposition", Lean.Json.str sample.request.proposition),
      ("allowedAxioms", Lean.Json.arr (sample.request.allowedAxioms.map Lean.Json.str).toArray)
    ]),
    ("evidence", Lean.Json.mkObj [
      ("declaration", Lean.Json.str sample.evidence.declaration),
      ("proposition", Lean.Json.str sample.evidence.proposition),
      ("propertyDeclaration", Lean.Json.str sample.evidence.propertyDeclaration),
      ("propertyProposition", Lean.Json.str sample.evidence.propertyProposition),
      ("status", Lean.Json.str (statusName sample.evidence.status)),
      ("fresh", Lean.Json.bool sample.evidence.fresh),
      ("axioms", Lean.Json.arr (sample.evidence.axioms.map Lean.Json.str).toArray),
      ("searchOutcome", Lean.Json.str (searchOutcomeName sample.evidence.searchOutcome))
    ]),
    ("expectedStatus", Lean.Json.str (reportStatusName (reportPolicy sample.request sample.evidence)))
  ]

def refundAssumption : BoolExpr :=
  .and
    (.and
      (.and
        (.compare .le (.lit 0) (.var "refunded"))
        (.compare .le (.var "refunded") (.var "captured")))
      (.compare .lt (.lit 0) (.var "amount")))
    (.compare .le (.var "amount")
      (.sub (.var "captured") (.var "refunded")))

def refundConclusion : BoolExpr :=
  .compare .le
    (.add (.var "refunded") (.var "amount"))
    (.var "captured")

def refundBindings : List BindingSpec := [
  { name := "captured", jsonType := "integer", leanType := "Int" },
  { name := "refunded", jsonType := "integer", leanType := "Int" },
  { name := "amount", jsonType := "integer", leanType := "Int" }
]

def refundAssignments : List SampleAssignment := [
  { name := "accepted-refund",
    ints := [("captured", 1000), ("refunded", 400), ("amount", 600)],
    bools := [] },
  { name := "over-cap-rejected",
    ints := [("captured", 1000), ("refunded", 400), ("amount", 601)],
    bools := [] },
  { name := "large-integer",
    ints := [("captured", 9007199254740993), ("refunded", 1), ("amount", 2)],
    bools := [] }
]

def mixedBindings : List BindingSpec := [
  { name := "x", jsonType := "integer", leanType := "Int" },
  { name := "y", jsonType := "integer", leanType := "Int" },
  { name := "flag", jsonType := "boolean", leanType := "Bool" }
]

def mixedAssumption : BoolExpr :=
  .and
    (.boolVar "flag")
    (.and
      (.compare .le (.add (.var "x") (.lit (-3))) (.var "y"))
      (.compare .ge (.var "y") (.lit 0)))

def mixedConclusion : BoolExpr :=
  .compare .ne
    (.sub (.var "x") (.var "y"))
    (.add (.var "y") (.lit 1))

def mixedAssignments : List SampleAssignment := [
  { name := "holding",
    ints := [("x", 6), ("y", 2)],
    bools := [("flag", true)] },
  { name := "violating",
    ints := [("x", 5), ("y", 2)],
    bools := [("flag", true)] },
  { name := "assumption-false",
    ints := [("x", 5), ("y", 2)],
    bools := [("flag", false)] }
]

def literalBindings : List BindingSpec := [
  { name := "flag", jsonType := "boolean", leanType := "Bool" }
]

def literalAssumption : BoolExpr :=
  .and (.lit true) (.boolVar "flag")

def literalConclusion : BoolExpr :=
  .lit false

def literalAssignments : List SampleAssignment := [
  { name := "true-flag",
    ints := [],
    bools := [("flag", true)] }
]

def hygienicBindings : List BindingSpec := [
  { name := "_x", jsonType := "integer", leanType := "Int" },
  { name := "x", jsonType := "integer", leanType := "Int" },
  { name := "__x__", jsonType := "integer", leanType := "Int" },
  { name := "v0_x", jsonType := "integer", leanType := "Int" }
]

def hygienicAssumption : BoolExpr :=
  .and
    (.compare .le (.var "_x") (.var "x"))
    (.and
      (.compare .le (.var "x") (.var "__x__"))
      (.compare .le (.var "__x__") (.var "v0_x")))

def hygienicConclusion : BoolExpr :=
  .compare .le (.var "x") (.var "v0_x")

def hygienicAssignments : List SampleAssignment := [
  { name := "ordered",
    ints := [("_x", 1), ("x", 2), ("__x__", 3), ("v0_x", 4)],
    bools := [] },
  { name := "violating",
    ints := [("_x", 1), ("x", 4), ("__x__", 3), ("v0_x", 5)],
    bools := [] }
]

def reportingTargetDeclaration : String :=
  "PestFormalGenerated.obligation_27afab32a7f882d2"

def reportingTargetProposition : String :=
  renderProposition (renderedBindingsAux 0 literalBindings) literalAssumption literalConclusion

def reportingRequest : Request :=
  { declaration := reportingTargetDeclaration
    proposition := reportingTargetProposition
    allowedAxioms := ["propext", "Classical.choice", "Quot.sound"] }

def reportingEvidence : Evidence :=
  { declaration := reportingRequest.declaration
    proposition := reportingRequest.proposition
    propertyDeclaration := reportingTargetDeclaration
    propertyProposition := reportingTargetProposition
    status := .complete
    fresh := true
    axioms := ["propext", "Quot.sound"]
    searchOutcome := .unknown }

def reportingSamples : List ReportSample := [
  { name := "complete-requested",
    request := reportingRequest,
    evidence := reportingEvidence },
  { name := "unrelated-request",
    request := sampleRequest,
    evidence := { reportingEvidence with
      declaration := sampleRequest.declaration
      proposition := sampleRequest.proposition } },
  { name := "mismatched-declaration",
    request := reportingRequest,
    evidence := { reportingEvidence with declaration := "Other.theorem" } },
  { name := "mismatched-proposition",
    request := reportingRequest,
    evidence := { reportingEvidence with
      proposition := "∀ (n : Nat), n = n" } },
  { name := "rejected-custom-axiom",
    request := reportingRequest,
    evidence := { reportingEvidence with
      axioms := ["propext", "customBlackBox"] } },
  { name := "sorry-axiom-never-allowed",
    request := { reportingRequest with
      allowedAxioms := reportingRequest.allowedAxioms ++ ["sorryAx"] },
    evidence := { reportingEvidence with axioms := ["propext", "sorryAx"] } },
  { name := "trusted-custom-axiom",
    request := { reportingRequest with
      allowedAxioms := reportingRequest.allowedAxioms ++ ["customBlackBox"] },
    evidence := { reportingEvidence with axioms := ["propext", "customBlackBox"] } },
  { name := "stale-evidence",
    request := reportingRequest,
    evidence := { reportingEvidence with fresh := false } },
  { name := "timeout",
    request := reportingRequest,
    evidence := { reportingEvidence with status := .timeout } },
  { name := "search-only",
    request := reportingRequest,
    evidence := { reportingEvidence with status := .searchOnly, searchOutcome := .refuted } },
  { name := "incomplete",
    request := reportingRequest,
    evidence := { reportingEvidence with status := .incomplete } },
  { name := "mismatched-property-declaration",
    request := reportingRequest,
    evidence := { reportingEvidence with propertyDeclaration := "Other.property" } },
  { name := "mismatched-property-proposition",
    request := reportingRequest,
    evidence := { reportingEvidence with propertyProposition := "True" } },
  { name := "stale-mismatched-property",
    request := reportingRequest,
    evidence := { reportingEvidence with
      fresh := false
      propertyDeclaration := "Other.property" } },
  { name := "search-only-unknown",
    request := reportingRequest,
    evidence := { reportingEvidence with status := .searchOnly, searchOutcome := .unknown } },
  { name := "search-only-timeout",
    request := reportingRequest,
    evidence := { reportingEvidence with status := .searchOnly, searchOutcome := .timeout } },
  { name := "search-only-invalid",
    request := reportingRequest,
    evidence := { reportingEvidence with status := .searchOnly, searchOutcome := .invalidSpecification } }
]

def fixtureJson : Lean.Json :=
  Lean.Json.mkObj [
    ("format", Lean.Json.str "pest-formal-self-verification"),
    ("version", Lean.Json.num 1),
    ("translationSamples", Lean.Json.arr #[
      translationSampleJson "refund-cap" refundBindings refundAssumption
        refundConclusion refundAssignments,
      translationSampleJson "mixed-boolean" mixedBindings mixedAssumption
        mixedConclusion mixedAssignments,
      translationSampleJson "boolean-literals" literalBindings literalAssumption
        literalConclusion literalAssignments,
      translationSampleJson "hygienic-underscores" hygienicBindings hygienicAssumption
        hygienicConclusion hygienicAssignments
    ]),
    ("reportingSamples", Lean.Json.arr (reportingSamples.map reportingSampleJson).toArray)
  ]

end Formal.SelfVerification.Fixture

open Formal.SelfVerification.Fixture

def main : IO Unit :=
  IO.println (fixtureJson.compress)
