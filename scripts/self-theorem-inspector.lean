namespace SelfVerificationManifestCheck

open Lean Elab Command Meta

/- Independent Lean-side checks: all needed theorem data is embedded by
`scripts/verify-self-theorems.php` from the reviewed manifest; nothing from
the Pest Formal PHP verifier or its proof cache is consulted. -/
run_cmd do
  let env ← getEnv
  let mut failures : List String := []
  let mut checked : Nat := 0

  for (name, expectedType, required) in expectedTheorems do
    let declName := name.splitOn "." |>.foldl (fun n part => Name.mkStr n part) Name.anonymous

    match env.find? declName with
    | none =>
        if required then
          failures := failures ++ [s!"Missing required theorem: {name}"]
        else
          IO.println s!"SKIP optional theorem: {name}"
    | some info =>
        match info with
        | .thmInfo _ =>
            let typeResult ← liftTermElabM do
              match Parser.runParserCategory env `term expectedType with
              | .error error =>
                  pure (Except.error s!"Expected type for {name} could not be parsed: {error}")
              | .ok stx =>
                  try
                    let expectedExpr ← Term.elabTerm stx (some (mkSort Level.zero))
                    Term.synthesizeSyntheticMVarsNoPostponing
                    let expectedExpr ← instantiateMVars expectedExpr
                    let expectedExprType ← instantiateMVars (← inferType expectedExpr)
                    let isClosed (e : Expr) : Bool :=
                      !e.hasMVar && !e.hasExprMVar && !e.hasLevelMVar && !e.hasFVar
                        && !e.hasLevelParam && !e.hasSyntheticSorry && !e.hasSorry
                    if !isClosed expectedExpr || !isClosed expectedExprType then
                      pure (Except.error s!"Expected type for {name} must be a closed proposition without placeholders, metavariables or synthetic sorry.")
                    else
                      let isProp ← withoutModifyingMCtx do
                        isDefEq expectedExprType (mkSort Level.zero)
                      if !isProp then
                        pure (Except.error s!"Expected type for {name} must have type Prop.")
                      else
                        let actualType ← instantiateMVars info.type
                        let sameType ← withoutModifyingMCtx do
                          isDefEq expectedExpr actualType
                        if sameType then
                          pure (Except.ok ())
                        else
                          let rendered ← PrettyPrinter.ppExpr actualType
                          pure (Except.error s!"Type mismatch for {name}: expected {expectedType}, actual {toString rendered}")
                  catch exception =>
                    let message ← exception.toMessageData.toString
                    pure (Except.error s!"Expected type for {name} could not be elaborated: {message}")

            match typeResult with
            | .error message =>
                failures := failures ++ [message]
            | .ok () =>
                let axioms ← collectAxioms declName
                let axiomNames := axioms.toList.map toString
                let disallowed := axiomNames.filter
                  (fun axiomName => axiomName == "sorryAx" || !allowedAxioms.contains axiomName)
                if disallowed.isEmpty then
                  checked := checked + 1
                  let renderedAxioms := String.intercalate ", " axiomNames
                  IO.println s!"PASS {name} axioms=[{renderedAxioms}]"
                else
                  let renderedDisallowed := String.intercalate ", " disallowed
                  failures := failures ++ [s!"Disallowed axioms for {name}: {renderedDisallowed}"]
        | _ =>
            if required then
              failures := failures ++ [s!"Declaration {name} is not a theorem"]

  if failures.isEmpty then
    IO.println s!"Self-verification manifest check passed: {checked} theorem(s) matched reviewed names, types and allowed axioms."
  else
    for failure in failures do
      IO.println s!"FAIL {failure}"
    throwError "self-verification manifest check failed"

end SelfVerificationManifestCheck
