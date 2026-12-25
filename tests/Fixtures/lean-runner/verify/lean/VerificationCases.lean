namespace VerificationCases

theorem complete : 2 + 2 = 4 := by
  omega

theorem directSorry : 1 + 1 = 2 := by
  sorry

theorem helperSorry : 1 + 1 = 2 := by
  sorry

theorem indirectSorry : 1 + 1 = 2 := helperSorry

axiom customBlackBox : 2 + 2 = 4

theorem customAxiom : 2 + 2 = 4 := customBlackBox

theorem indirectCustom : 2 + 2 = 4 := customAxiom

def notATheorem : Nat := 1

end VerificationCases
