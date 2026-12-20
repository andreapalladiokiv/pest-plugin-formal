import Lean

open Lean Elab Command Meta

run_cmd do
  let declName := (← IO.getEnv "PEST_FORMAL_DECLARATION").getD ""
  let expectedOpt := (← IO.getEnv "PEST_FORMAL_EXPECTED")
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
    let expectedJson ← match expectedOpt with
      | none => pure Json.null
      | some expected =>
        liftTermElabM do
          let env ← getEnv
          match Parser.runParserCategory env `term expected with
          | .error e =>
            pure (Json.mkObj [("status", Json.str "invalid"), ("error", Json.str (toString e))])
          | .ok stx =>
            try
              let expectedExpr ← Term.elabTerm stx none
              Term.synthesizeSyntheticMVarsNoPostponing
              let expectedExpr ← instantiateMVars expectedExpr
              let actual ← instantiateMVars info.type
              let ok ← isDefEq expectedExpr actual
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
