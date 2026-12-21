import Lean

open Lean Elab Command Meta

run_cmd do
  let declName := (← IO.getEnv "PEST_FORMAL_DECLARATION").getD ""
  let expectedFileOpt ← IO.getEnv "PEST_FORMAL_EXPECTED_FILE"
  let name := declName.splitOn "." |>.foldl (fun n part => Name.mkStr n part) Name.anonymous
  let env ← getEnv
  match env.find? name with
  | none =>
    let json := Json.mkObj [("status", Json.str "missing")]
    IO.println ("PEST_FORMAL_JSON:" ++ json.compress)
  | some info =>
    let kind := match info with
      | .thmInfo _ => "theorem"
      | .defnInfo _ => "definition"
      | .axiomInfo _ => "axiom"
      | .opaqueInfo _ => "opaque"
      | .inductInfo _ => "inductive"
      | .ctorInfo _ => "constructor"
      | .recInfo _ => "recursor"
      | .quotInfo _ => "quotient"
    let axioms ← collectAxioms name
    let typeStr ← liftTermElabM do
      let e ← instantiateMVars info.type
      pure (toString (← PrettyPrinter.ppExpr e))
    let expectedJson ← match expectedFileOpt with
      | none => pure Json.null
      | some expectedPath =>
        let expected ← IO.FS.readFile expectedPath
        liftTermElabM do
          let env ← getEnv
          match Parser.runParserCategory env `term expected with
          | .error e =>
            pure (Json.mkObj [("status", Json.str "invalid"), ("error", Json.str (toString e))])
          | .ok stx =>
            try
              let expectedExpr ← Term.elabTerm stx (some (mkSort Level.zero))
              Term.synthesizeSyntheticMVarsNoPostponing
              let expectedExpr ← instantiateMVars expectedExpr
              let expectedType ← instantiateMVars (← inferType expectedExpr)
              let isClosed (e : Expr) : Bool :=
                !e.hasMVar && !e.hasExprMVar && !e.hasLevelMVar && !e.hasFVar
                  && !e.hasLevelParam && !e.hasSyntheticSorry && !e.hasSorry
              if !isClosed expectedExpr || !isClosed expectedType then
                pure (Json.mkObj [
                  ("status", Json.str "invalid"),
                  ("error", Json.str "Expected proposition must be a closed term without placeholders, metavariables or synthetic sorry.")
                ])
              else
                let isProp ← withoutModifyingMCtx do
                  isDefEq expectedType (mkSort Level.zero)
                if !isProp then
                  pure (Json.mkObj [
                    ("status", Json.str "invalid"),
                    ("error", Json.str "Expected proposition must have type Prop.")
                  ])
                else
                  let actual ← instantiateMVars info.type
                  let ok ← withoutModifyingMCtx do
                    isDefEq expectedExpr actual
                  pure (Json.mkObj [("status", Json.str (if ok then "matches" else "mismatch"))])
            catch ex =>
              let message ← ex.toMessageData.toString
              pure (Json.mkObj [("status", Json.str "invalid"), ("error", Json.str message)])
    let json := Json.mkObj [
      ("status", Json.str "ok"),
      ("kind", Json.str kind),
      ("type", Json.str typeStr),
      ("axioms", Json.arr ((axioms.toList.map fun a => Json.str (toString a)).toArray)),
      ("expected", expectedJson)
    ]
    IO.println ("PEST_FORMAL_JSON:" ++ json.compress)
