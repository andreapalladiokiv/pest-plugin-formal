/-
Self-verification model for Pest Formal's own translation and reporting
pipeline.

The integer/Boolean expression fragment below is independent of the PHP
implementation: `evalInt`/`evalBool` define reference evaluation over every
well-typed assignment, while `leanTranslateInt`/`leanTranslateBool` model the
meaning of the Lean proposition emitted by `LeanObligationGenerator`. Structural
induction proves that modeled translation preserves evaluation for every
assignment, including assumptions and implication.

The reporting state machine models when `VerificationOutcomeStatus::Proven`
may be emitted. It is a separate model from the PHP verifier and reporter; PHP
conformance samples are checked against this model in PHP tests and are never
folded into the universally quantified Lean theorems here.
-/
namespace Formal.SelfVerification

/-! ## Expression fragment and independent reference semantics -/

inductive CompareOp where
  | lt
  | le
  | gt
  | ge
  | eq
  | ne
  deriving Repr, DecidableEq, BEq

inductive IntExpr where
  | lit (value : Int)
  | var (name : String)
  | add (left right : IntExpr)
  | sub (left right : IntExpr)
  deriving Repr, DecidableEq, BEq

inductive BoolExpr where
  | lit (value : Bool)
  | boolVar (name : String)
  | compare (op : CompareOp) (left right : IntExpr)
  | and (left right : BoolExpr)
  deriving Repr, DecidableEq, BEq

/-- A well-typed assignment maps integer variables to mathematical integers and
Boolean variables to Booleans. -/
structure Assignment where
  ints : String → Int
  bools : String → Bool

def evalCompare : CompareOp → Int → Int → Bool
  | .lt, left, right => decide (left < right)
  | .le, left, right => decide (left ≤ right)
  | .gt, left, right => decide (left > right)
  | .ge, left, right => decide (left ≥ right)
  | .eq, left, right => decide (left = right)
  | .ne, left, right => decide (left ≠ right)

/-- Independent reference evaluation of the supported integer fragment. -/
def evalInt (environment : Assignment) : IntExpr → Int
  | .lit value => value
  | .var name => environment.ints name
  | .add left right => evalInt environment left + evalInt environment right
  | .sub left right => evalInt environment left - evalInt environment right

/-- Independent reference evaluation of the supported Boolean fragment. -/
def evalBool (environment : Assignment) : BoolExpr → Bool
  | .lit value => value
  | .boolVar name => environment.bools name
  | .compare op left right =>
      evalCompare op (evalInt environment left) (evalInt environment right)
  | .and left right => evalBool environment left && evalBool environment right

/-! ## Modeled Lean translation -/

/-- Meaning of the Lean integer expression emitted by the obligation
translator (`+`, `-`, literals and hygienically named variables). -/
def leanTranslateInt (environment : Assignment) : IntExpr → Int
  | .lit value => value
  | .var name => environment.ints name
  | .add left right =>
      leanTranslateInt environment left + leanTranslateInt environment right
  | .sub left right =>
      leanTranslateInt environment left - leanTranslateInt environment right

/-- Meaning of the Lean relational operator emitted for a comparison. -/
def leanCompare : CompareOp → Int → Int → Prop
  | .lt, left, right => left < right
  | .le, left, right => left ≤ right
  | .gt, left, right => left > right
  | .ge, left, right => left ≥ right
  | .eq, left, right => left = right
  | .ne, left, right => left ≠ right

/-- Meaning of the Lean proposition emitted by the obligation translator for a
Boolean expression: `<`, `≤`, `>`, `≥`, `=`, `≠`, `∧`, `True`/`False` and
Boolean variables rendered as `(name = true)`. -/
def leanTranslateBool (environment : Assignment) : BoolExpr → Prop
  | .lit value => value = true
  | .boolVar name => environment.bools name = true
  | .compare op left right =>
      leanCompare op
        (leanTranslateInt environment left)
        (leanTranslateInt environment right)
  | .and left right =>
      leanTranslateBool environment left ∧ leanTranslateBool environment right

/-- The generated implication `assumption → conclusion`. -/
def leanTranslateObligation (assumption conclusion : BoolExpr)
    (environment : Assignment) : Prop :=
  leanTranslateBool environment assumption → leanTranslateBool environment conclusion

/-- Reference truth of the obligation under an assignment. -/
def evalObligation (assumption conclusion : BoolExpr) (environment : Assignment) : Prop :=
  evalBool environment assumption = true → evalBool environment conclusion = true

/-! ## Structural induction: translation preserves evaluation -/

theorem evalCompare_iff_leanCompare (op : CompareOp) (left right : Int) :
    evalCompare op left right = true ↔ leanCompare op left right := by
  cases op <;> simp [evalCompare, leanCompare]

theorem leanTranslateInt_eq_evalInt (expression : IntExpr)
    (environment : Assignment) :
    leanTranslateInt environment expression = evalInt environment expression := by
  induction expression with
  | lit value => rfl
  | var name => rfl
  | add left right leftIh rightIh =>
      simp [leanTranslateInt, evalInt, leftIh, rightIh]
  | sub left right leftIh rightIh =>
      simp [leanTranslateInt, evalInt, leftIh, rightIh]

/-- Structural induction on Boolean expressions: the modeled Lean proposition
has exactly the reference truth value under every well-typed assignment. -/
theorem leanTranslateBool_iff_evalBool (expression : BoolExpr)
    (environment : Assignment) :
    leanTranslateBool environment expression ↔ evalBool environment expression = true := by
  induction expression with
  | lit value =>
      cases value <;> simp [leanTranslateBool, evalBool]
  | boolVar name =>
      simp [leanTranslateBool, evalBool]
  | compare op left right =>
      simp only [leanTranslateBool, evalBool, leanTranslateInt_eq_evalInt,
        evalCompare_iff_leanCompare]
  | and left right leftIh rightIh =>
      simp [leanTranslateBool, evalBool, leftIh, rightIh]

theorem leanTranslateObligation_iff_evalObligation
    (assumption conclusion : BoolExpr) (environment : Assignment) :
    leanTranslateObligation assumption conclusion environment ↔
      evalObligation assumption conclusion environment := by
  simp [leanTranslateObligation, evalObligation, leanTranslateBool_iff_evalBool]

/-- Under every well-typed assignment, if the assumption evaluates to true and
the modeled translation of the implication holds, the conclusion evaluates to
true. This is the soundness statement for generated property obligations. -/
theorem translated_obligation_sound (assumption conclusion : BoolExpr)
    (environment : Assignment)
    (hassumption : evalBool environment assumption = true)
    (htranslated : leanTranslateObligation assumption conclusion environment) :
    evalBool environment conclusion = true := by
  have hassumption' : leanTranslateBool environment assumption :=
    (leanTranslateBool_iff_evalBool assumption environment).mpr hassumption
  have hconclusion : leanTranslateBool environment conclusion :=
    htranslated hassumption'
  exact (leanTranslateBool_iff_evalBool conclusion environment).mp hconclusion

/-! ## Modeled concrete syntax of generated obligations -/

/-- Lookup a hygienic Lean binder name for an expression variable. -/
def hygienicNameOf (names : List (String × String)) (name : String) : String :=
  match names.find? (fun entry => entry.1 == name) with
  | some entry => entry.2
  | none => s!"missing_{name}"

def renderCompareSymbol : CompareOp → String
  | .lt => "<"
  | .le => "≤"
  | .gt => ">"
  | .ge => "≥"
  | .eq => "="
  | .ne => "≠"

/-- Render the integer fragment exactly as `LeanObligationGenerator` emits it
for our reviewed samples. -/
def renderInt (names : List (String × String)) : IntExpr → String
  | .lit value =>
      if value < 0 then "(" ++ toString value ++ ")" else toString value
  | .var name => hygienicNameOf names name
  | .add left right =>
      "(" ++ renderInt names left ++ " + " ++ renderInt names right ++ ")"
  | .sub left right =>
      "(" ++ renderInt names left ++ " - " ++ renderInt names right ++ ")"

/-- Render the Boolean fragment emitted by `LeanObligationGenerator`. -/
def renderBool (names : List (String × String)) : BoolExpr → String
  | .lit true => "True"
  | .lit false => "False"
  | .boolVar name => "(" ++ hygienicNameOf names name ++ " = true)"
  | .compare op left right =>
      "(" ++ renderInt names left ++ " " ++ renderCompareSymbol op ++ " " ++
        renderInt names right ++ ")"
  | .and left right =>
      "(" ++ renderBool names left ++ " ∧ " ++ renderBool names right ++ ")"

def joinWith (separator : String) : List String → String
  | [] => ""
  | [only] => only
  | head :: tail => head ++ separator ++ joinWith separator tail

/-- Render the complete generated theorem proposition for a list of reviewed
bindings `(sourceName, hygienicName, leanType)`. -/
def renderProposition (bindings : List (String × String × String))
    (assumption conclusion : BoolExpr) : String :=
  let names := bindings.map (fun binding => (binding.1, binding.2.1))
  let binders := bindings.map (fun binding => "(" ++ binding.2.1 ++ " : " ++ binding.2.2 ++ ")")
  let quantifiers := joinWith " " binders
  "∀ " ++ quantifiers ++ ", " ++ "(" ++ "(" ++ renderBool names assumption ++ ") → (" ++
    renderBool names conclusion ++ "))"

/-! ## Reporting policy state machine -/

/-- The request a caller submitted. `allowedAxioms` mirrors `AxiomPolicy`. -/
structure Request where
  declaration : String
  proposition : String
  allowedAxioms : List String
  deriving Repr, DecidableEq, BEq

inductive EvidenceStatus where
  | complete
  | incomplete
  | timeout
  | searchOnly
  deriving Repr, DecidableEq, BEq

/-- Outcome of the bounded counterexample search that produces search-only
evidence. Bounded search can refute a violating property, time out, exhaust
its bounds (unknown), or reject an invalid specification. -/
inductive SearchOutcome where
  | unknown
  | refuted
  | timeout
  | invalidSpecification
  deriving Repr, DecidableEq, BEq

/-- Evidence supplied to the reporting policy. It separately records the
declaration name, proposition, generated property obligation identity,
completion status, freshness, bounded-search outcome and transitive axiom
dependencies so that a verdict cannot be reused for another request or
property. -/
structure Evidence where
  declaration : String
  proposition : String
  propertyDeclaration : String
  propertyProposition : String
  status : EvidenceStatus
  fresh : Bool
  axioms : List String
  searchOutcome : SearchOutcome
  deriving Repr, DecidableEq, BEq

inductive ReportStatus where
  | proven
  | refuted
  | timeout
  | unknown
  | unsupported
  | invalidSpecification
  deriving Repr, DecidableEq, BEq

/-- `sorryAx` can never be allowed, even if it appears in the request list. -/
def axiomAllowed (request : Request) (axiomName : String) : Bool :=
  axiomName != "sorryAx" && request.allowedAxioms.contains axiomName

def axiomsAccepted (request : Request) (evidence : Evidence) : Bool :=
  evidence.axioms.all (axiomAllowed request)

/-- Reporting policy matching the PHP outcome vocabulary:
`timeout`, `refuted` / `unknown` / `timeout` / `invalidSpecification` for
search-only evidence, `unknown` (incomplete), `unsupported` (stale),
`invalidSpecification` (mismatched request, mismatched generated property
obligation or rejected axioms) and `proven` only when complete, fresh evidence
matches the requested declaration and proposition, the generated property
obligation identity, and every transitive axiom is allowed. -/
def reportPolicy (request : Request) (evidence : Evidence) : ReportStatus :=
  match evidence.status with
  | .timeout => .timeout
  | .searchOnly =>
      match evidence.searchOutcome with
      | .unknown => .unknown
      | .refuted => .refuted
      | .timeout => .timeout
      | .invalidSpecification => .invalidSpecification
  | .incomplete => .unknown
  | .complete =>
      if evidence.declaration ≠ request.declaration then
        .invalidSpecification
      else if evidence.proposition ≠ request.proposition then
        .invalidSpecification
      else if evidence.propertyDeclaration ≠ request.declaration then
        .invalidSpecification
      else if evidence.propertyProposition ≠ request.proposition then
        .invalidSpecification
      else if evidence.fresh = false then
        .unsupported
      else if axiomsAccepted request evidence = false then
        .invalidSpecification
      else
        .proven

theorem reportPolicy_proven_iff (request : Request) (evidence : Evidence) :
    reportPolicy request evidence = .proven ↔
      evidence.status = .complete ∧
      evidence.declaration = request.declaration ∧
      evidence.proposition = request.proposition ∧
      evidence.fresh = true ∧
      axiomsAccepted request evidence = true ∧
      evidence.propertyDeclaration = request.declaration ∧
      evidence.propertyProposition = request.proposition := by
  cases hstatus : evidence.status with
  | complete =>
      simp only [reportPolicy, hstatus]
      by_cases hdeclaration : evidence.declaration = request.declaration
      · by_cases hproposition : evidence.proposition = request.proposition
        · by_cases hpropertyDeclaration : evidence.propertyDeclaration = request.declaration
          · by_cases hpropertyProposition : evidence.propertyProposition = request.proposition
            · by_cases hfresh : evidence.fresh = true
              · by_cases haxioms : axiomsAccepted request evidence = true
                · simp [hdeclaration, hproposition, hpropertyDeclaration, hpropertyProposition, hfresh, haxioms]
                · simp [hdeclaration, hproposition, hpropertyDeclaration, hpropertyProposition, hfresh, haxioms]
              · simp [hdeclaration, hproposition, hpropertyDeclaration, hpropertyProposition, hfresh]
            · simp [hdeclaration, hproposition, hpropertyDeclaration, hpropertyProposition]
          · simp [hdeclaration, hproposition, hpropertyDeclaration]
        · simp [hdeclaration, hproposition]
      · simp [hdeclaration]
  | incomplete => simp [reportPolicy, hstatus]
  | timeout => simp [reportPolicy, hstatus]
  | searchOnly =>
      cases hsearch : evidence.searchOutcome <;> simp [reportPolicy, hstatus, hsearch]

/-- The universal safety property of the reporting model: `proven` is emitted
only for complete, fresh evidence about the exact requested declaration and
proposition, with every axiom accepted. -/
theorem reportPolicy_proven_implies_complete_requested_evidence
    (request : Request) (evidence : Evidence)
    (hproven : reportPolicy request evidence = .proven) :
    evidence.status = .complete ∧
      evidence.declaration = request.declaration ∧
      evidence.proposition = request.proposition ∧
      evidence.fresh = true ∧
      axiomsAccepted request evidence = true := by
  have h := (reportPolicy_proven_iff request evidence).mp hproven
  exact ⟨h.1, h.2.1, h.2.2.1, h.2.2.2.1, h.2.2.2.2.1⟩

theorem mismatched_declaration_not_proven (request : Request) (evidence : Evidence)
    (hmismatch : evidence.declaration ≠ request.declaration) :
    reportPolicy request evidence ≠ .proven := by
  intro hproven
  exact hmismatch ((reportPolicy_proven_iff request evidence).mp hproven).2.1

theorem mismatched_proposition_not_proven (request : Request) (evidence : Evidence)
    (hmismatch : evidence.proposition ≠ request.proposition) :
    reportPolicy request evidence ≠ .proven := by
  intro hproven
  exact hmismatch ((reportPolicy_proven_iff request evidence).mp hproven).2.2.1

theorem mismatched_property_declaration_not_proven (request : Request) (evidence : Evidence)
    (hmismatch : evidence.propertyDeclaration ≠ request.declaration) :
    reportPolicy request evidence ≠ .proven := by
  intro hproven
  exact hmismatch ((reportPolicy_proven_iff request evidence).mp hproven).2.2.2.2.2.1

theorem mismatched_property_proposition_not_proven (request : Request) (evidence : Evidence)
    (hmismatch : evidence.propertyProposition ≠ request.proposition) :
    reportPolicy request evidence ≠ .proven := by
  intro hproven
  exact hmismatch ((reportPolicy_proven_iff request evidence).mp hproven).2.2.2.2.2.2

theorem stale_evidence_not_proven (request : Request) (evidence : Evidence)
    (hstale : evidence.fresh = false) :
    reportPolicy request evidence ≠ .proven := by
  intro hproven
  have hfresh := ((reportPolicy_proven_iff request evidence).mp hproven).2.2.2.1
  rw [hstale] at hfresh
  cases hfresh

theorem timeout_evidence_not_proven (request : Request) (evidence : Evidence)
    (htimeout : evidence.status = .timeout) :
    reportPolicy request evidence ≠ .proven := by
  intro hproven
  have hcomplete := ((reportPolicy_proven_iff request evidence).mp hproven).1
  rw [htimeout] at hcomplete
  cases hcomplete

theorem search_only_evidence_not_proven (request : Request) (evidence : Evidence)
    (hsearch : evidence.status = .searchOnly) :
    reportPolicy request evidence ≠ .proven := by
  intro hproven
  have hcomplete := ((reportPolicy_proven_iff request evidence).mp hproven).1
  rw [hsearch] at hcomplete
  cases hcomplete

theorem incomplete_evidence_not_proven (request : Request) (evidence : Evidence)
    (hincomplete : evidence.status = .incomplete) :
    reportPolicy request evidence ≠ .proven := by
  intro hproven
  have hcomplete := ((reportPolicy_proven_iff request evidence).mp hproven).1
  rw [hincomplete] at hcomplete
  cases hcomplete

theorem sorry_axiom_never_allowed (request : Request) :
    axiomAllowed request "sorryAx" = false := by
  simp [axiomAllowed]

theorem List.all_eq_false_of_member {α : Type} (predicate : α → Bool)
    (items : List α) (item : α) (hmember : item ∈ items)
    (hfalse : predicate item = false) : items.all predicate = false := by
  induction items with
  | nil => simp at hmember
  | cons head tail inductionHypothesis =>
      simp only [List.all_cons]
      rcases List.mem_cons.mp hmember with rfl | htail
      · simp [hfalse]
      · have htailFalse : tail.all predicate = false :=
          inductionHypothesis htail
        simp [htailFalse]

theorem axiomsAccepted_eq_false_of_member (request : Request) (evidence : Evidence)
    (axiomName : String) (hmember : axiomName ∈ evidence.axioms)
    (hallowed : axiomAllowed request axiomName = false) :
    axiomsAccepted request evidence = false :=
  List.all_eq_false_of_member (axiomAllowed request) evidence.axioms axiomName hmember hallowed

theorem rejected_axiom_not_proven (request : Request) (evidence : Evidence)
    (axiomName : String) (hmember : axiomName ∈ evidence.axioms)
    (hdisallowed : axiomAllowed request axiomName = false) :
    reportPolicy request evidence ≠ .proven := by
  intro hproven
  have haxioms := ((reportPolicy_proven_iff request evidence).mp hproven).2.2.2.2.1
  rw [axiomsAccepted_eq_false_of_member request evidence axiomName hmember hdisallowed] at haxioms
  cases haxioms

theorem sorry_dependency_not_proven (request : Request) (evidence : Evidence)
    (hmember : "sorryAx" ∈ evidence.axioms) :
    reportPolicy request evidence ≠ .proven := by
  exact rejected_axiom_not_proven request evidence "sorryAx" hmember
    (sorry_axiom_never_allowed request)

/-- Concrete reviewed transitions of the policy used by the conformance
fixture exporter and documentation. -/
def sampleRequest : Request :=
  { declaration := "Formal.SelfVerification.leanTranslateBool_iff_evalBool"
    proposition := "∀ (e : BoolExpr) (env : Assignment), leanTranslateBool env e ↔ evalBool env e = true"
    allowedAxioms := ["propext", "Classical.choice", "Quot.sound"] }

def completeEvidence : Evidence :=
  { declaration := sampleRequest.declaration
    proposition := sampleRequest.proposition
    propertyDeclaration := sampleRequest.declaration
    propertyProposition := sampleRequest.proposition
    status := .complete
    fresh := true
    axioms := ["propext", "Quot.sound"]
    searchOutcome := .unknown }

theorem complete_requested_evidence_is_proven :
    reportPolicy sampleRequest completeEvidence = .proven := by
  simp [reportPolicy, sampleRequest, completeEvidence, axiomsAccepted, axiomAllowed]

theorem timeout_sample_is_timeout :
    reportPolicy sampleRequest { completeEvidence with status := .timeout } = .timeout := by
  simp [reportPolicy]

theorem search_only_sample_is_unknown :
    reportPolicy sampleRequest { completeEvidence with status := .searchOnly } = .unknown := by
  simp [reportPolicy, completeEvidence]

theorem search_only_refuted_sample_is_refuted :
    reportPolicy sampleRequest { completeEvidence with status := .searchOnly, searchOutcome := .refuted } = .refuted := by
  simp [reportPolicy]

theorem search_only_timeout_sample_is_timeout :
    reportPolicy sampleRequest { completeEvidence with status := .searchOnly, searchOutcome := .timeout } = .timeout := by
  simp [reportPolicy]

theorem search_only_invalid_sample_is_invalid :
    reportPolicy sampleRequest { completeEvidence with status := .searchOnly, searchOutcome := .invalidSpecification } =
      .invalidSpecification := by
  simp [reportPolicy]

theorem stale_sample_is_unsupported :
    reportPolicy sampleRequest { completeEvidence with fresh := false } = .unsupported := by
  simp [reportPolicy, sampleRequest, completeEvidence]

theorem mismatched_declaration_sample_is_invalid :
    reportPolicy sampleRequest { completeEvidence with declaration := "Other.theorem" } =
      .invalidSpecification := by
  simp [reportPolicy, sampleRequest, completeEvidence]

theorem rejected_axiom_sample_is_invalid :
    reportPolicy sampleRequest { completeEvidence with axioms := ["propext", "customAxiom"] } =
      .invalidSpecification := by
  simp [reportPolicy, sampleRequest, completeEvidence, axiomsAccepted, axiomAllowed]

theorem sorry_sample_is_invalid :
    reportPolicy sampleRequest
      { completeEvidence with axioms := ["propext", "sorryAx"] } =
      .invalidSpecification := by
  simp [reportPolicy, sampleRequest, completeEvidence, axiomsAccepted, axiomAllowed]

theorem mismatched_property_declaration_sample_is_invalid :
    reportPolicy sampleRequest
      { completeEvidence with propertyDeclaration := "Other.property" } =
      .invalidSpecification := by
  simp [reportPolicy, sampleRequest, completeEvidence]

theorem mismatched_property_proposition_sample_is_invalid :
    reportPolicy sampleRequest
      { completeEvidence with propertyProposition := "True" } =
      .invalidSpecification := by
  simp [reportPolicy, sampleRequest, completeEvidence]

theorem stale_mismatched_property_sample_is_invalid :
    reportPolicy sampleRequest
      { completeEvidence with
        fresh := false
        propertyDeclaration := "Other.property" } =
      .invalidSpecification := by
  simp [reportPolicy, sampleRequest, completeEvidence]

theorem search_only_unknown_sample_is_unknown :
    reportPolicy sampleRequest
      { completeEvidence with status := .searchOnly, searchOutcome := .unknown } =
      .unknown := by
  simp [reportPolicy]

end Formal.SelfVerification
