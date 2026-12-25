namespace Audit

theorem cap : 2 + 2 = 4 := by
  omega

theorem other : 1 + 1 = 2 := by
  omega

theorem secret : 3 + 3 = 6 := by
  omega

axiom untrusted : 2 + 2 = 4

theorem usesUntrusted : 2 + 2 = 4 := untrusted

theorem unfinished : 1 + 1 = 2 := by
  sorry

end Audit
