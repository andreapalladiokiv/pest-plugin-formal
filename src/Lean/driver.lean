import Lean

-- Keep this driver free of `open` declarations: the expected proposition is
-- parsed and elaborated in the root namespace with no extra namespaces open, so
-- user declarations such as `Expr` are not shadowed by `Lean.Expr` and are not
-- ambiguous with it. All driver-internal names are fully qualified below.

run_cmd do
  let declName := (← IO.getEnv "PEST_FORMAL_DECLARATION").getD ""
  let expectedFileOpt ← IO.getEnv "PEST_FORMAL_EXPECTED_FILE"
  let name := declName.splitOn "." |>.foldl (fun n part => Lean.Name.mkStr n part) Lean.Name.anonymous
  let env ← Lean.MonadEnv.getEnv
  match env.find? name with
  | none =>
    let json := Lean.Json.mkObj [("status", Lean.Json.str "missing")]
    IO.println ("PEST_FORMAL_JSON:" ++ json.compress)
  | some (info : Lean.ConstantInfo) =>
    let kind := match info with
      | .thmInfo _ => "theorem"
      | .defnInfo _ => "definition"
      | .axiomInfo _ => "axiom"
      | .opaqueInfo _ => "opaque"
      | .inductInfo _ => "inductive"
      | .ctorInfo _ => "constructor"
      | .recInfo _ => "recursor"
      | .quotInfo _ => "quotient"
    let axioms ← Lean.collectAxioms name
    let typeStr ← Lean.Elab.Command.liftTermElabM do
      let e ← Lean.instantiateMVars info.type
      pure (toString (← Lean.PrettyPrinter.ppExpr e))
    let expectedJson ← match expectedFileOpt with
      | none => pure Lean.Json.null
      | some expectedPath =>
        let expected ← IO.FS.readFile expectedPath
        Lean.Elab.Command.liftTermElabM do
          let env ← Lean.MonadEnv.getEnv
          let invalid (message : String) : Lean.Json :=
            Lean.Json.mkObj [("status", Lean.Json.str "invalid"), ("error", Lean.Json.str message)]
          match Lean.Parser.runParserCategory env `term expected with
          | .error e =>
            pure (invalid (toString e))
          | .ok stx =>
            let resultJson ← try
                Lean.Elab.Term.withoutErrToSorry do
                  let expectedExpr ← Lean.Elab.Term.elabTerm stx (some (Lean.mkSort Lean.Level.zero))
                  Lean.Elab.Term.synthesizeSyntheticMVarsNoPostponing
                  let expectedExpr ← Lean.instantiateMVars expectedExpr
                  let expectedType ← Lean.instantiateMVars (← Lean.Meta.inferType expectedExpr)
                  let isClosed (e : Lean.Expr) : Bool :=
                    !e.hasMVar && !e.hasExprMVar && !e.hasLevelMVar && !e.hasFVar
                      && !e.hasLevelParam && !e.hasSyntheticSorry && !e.hasSorry
                  if !isClosed expectedExpr || !isClosed expectedType then
                    pure (invalid "Expected proposition must be a closed term without placeholders, metavariables or synthetic sorry.")
                  else
                    let isProp ← Lean.Meta.withoutModifyingMCtx do
                      Lean.Meta.isDefEq expectedType (Lean.mkSort Lean.Level.zero)
                    if !isProp then
                      pure (invalid "Expected proposition must have type Prop.")
                    else
                      let actual ← Lean.instantiateMVars info.type
                      let ok ← Lean.Meta.withoutModifyingMCtx do
                        Lean.Meta.isDefEq expectedExpr actual
                      pure (Lean.Json.mkObj [("status", Lean.Json.str (if ok then "matches" else "mismatch"))])
              catch ex =>
                let message ← ex.toMessageData.toString
                pure (invalid message)
            -- Expected-proposition diagnostics belong in the structured payload,
            -- not in Lean's process-level error output.
            let log ← Lean.Core.getAndEmptyMessageLog
            let errors ← log.toList.filterMapM fun (msg : Lean.Message) => do
              match msg.severity with
              | .error => pure (some (← Lean.Message.toString msg))
              | _ => pure none
            if errors.isEmpty then
              pure resultJson
            else
              pure (invalid (String.intercalate "\n" errors))
    let json := Lean.Json.mkObj [
      ("status", Lean.Json.str "ok"),
      ("kind", Lean.Json.str kind),
      ("type", Lean.Json.str typeStr),
      ("axioms", Lean.Json.arr ((axioms.toList.map fun a => Lean.Json.str (toString a)).toArray)),
      ("expected", expectedJson)
    ]
    IO.println ("PEST_FORMAL_JSON:" ++ json.compress)
