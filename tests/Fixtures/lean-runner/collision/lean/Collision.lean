structure Expr where
  n : Nat

theorem expr_refl : ∀ e : Expr, e.n = e.n := fun _ => rfl
