# Changelog

All notable changes to `sanchous98/pest-plugin-formal` are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/)
and versions follow semantic versioning.

## [Unreleased]

Tagging and publication remain **BLOCKED** pending maintainer authorization (see
[docs/release-checklist.md](docs/release-checklist.md)).

### Added

- Attribute-free constructor bound search (#68): when a class/constructor has no
  `#[Invariant]` or constructor `#[Requires]` attribute and a constructor or
  factory refuses sampled values, `checkContract()` searches both ends of each
  integer field's accepted range by halving between an accepted baseline and a
  refused value (others fields kept at accepted values), then adds the last
  accepted and first refused values and the accepted-value neighbours to the
  checked inputs. Halving takes about 63 constructor calls per end from
  `PHP_INT_MAX`/`PHP_INT_MIN` (bounded at 64 per end and 128 per field plus
  bounded anchor checks), depends only on the seed and deterministic inputs,
  and records call counts/boundaries in `details.boundSearch`. The fallback
  finds only the edges of one continuous range (a constructor accepting only
  even numbers needs an attribute); bounds stated by `#[Invariant]` or
  constructor `#[Requires]` are used as they are without exploratory search.
  The Discount example without `#[Invariant]` now fails `checkContract()` for
  every seed 0..19; single-field, multi-field, value-object parameter,
  PHP_INT-bound, call-limit/determinism and attribute no-search regression
  tests and docs updated.
- Class invariants (#66): new repeatable `#[Invariant('...')]` class attribute
  (`Pest\Formal\Contract\Invariant`) and public `ClassInvariant` /
  `ClassInvariantDiscovery` discovery representation, including inherited
  parent-class and used-trait invariants with exact source spans. Conditions
  use contract PHP notation, may read `$this->field` (including private fields)
  and `self::CONSTANT`, refuse parameters and method calls, and are refused on
  enums/interfaces. `domainContract()` and the PHPStan rule validate invariant
  names, fields, constants, types and source spans. `checkContract()` generates
  receiver, parameter and nested value-object fields satisfying invariants
  (bounds/literals/neighbours tried), checks returned objects and mutable
  receivers after the call, and fails when no value satisfies an invariant.
  `checkContract(Class::class, '__construct')` accepts constructors: values
  satisfying the invariant must be accepted and violating values refused with
  an `Exception` (`Error` is a failure), trying both at bounds so e.g.
  `< 100` in place of `<= 100` is found; promoted parameters or a
  `ValueObjectMapping` establish the parameter-to-field relation, and where it
  is unknown only built objects are checked with a visible note. Documentation
  states that `#[Invariant]` checks nothing in a running application and
  constructors keep their own checks; README attribute table updated.
- Constructor contracts (#67): `#[Requires]` and `#[Ensures]` on
  `__construct` are discovered, domain/PHPStan-validated and accepted by
  `checkContract(Class::class, '__construct')`; constructor has no return type.
  Generated objects built through a constructor use only arguments satisfying
  its `Requires`, with bounds/literals tried; `Requires`-satisfying arguments
  must be accepted by the constructor check while violating arguments are the
  caller's duty. Constructor `Ensures` may read `$this->field` as
  after-construction state, including non-readonly fields (documented
  decision); constructor calls in conditions and `$this` in constructor
  `Requires` are refused. When a mapping factory builds an object, constructor
  attributes are not ignored silently: the check prints a visible note, and
  unknown parameter-to-field mappings for generated objects fail closed.
  README explains when to use `Invariant` versus `Requires` on a constructor.
- Receiver, `self` and `static` contract support (#64): `$this->field` reads
  mapped fields (explicit `ValueObjectMapping`) or reflected class properties
  including private fields in `Requires`/`Ensures`; `$this` in an enum method
  is the case (`$this === self::Draft`, exhaustive `match ($this)`) and
  contracts on enum methods are discovered, domain-validated/PHPStan-checked
  and sampled-checked; `$this` in a static method is refused. Reading
  `$this->field` in `Ensures` requires a `readonly` field and non-readonly
  fields are refused with the ambiguous before/after reason until Remember
  (Later) in discovery, domain validation/PHPStan and runtime checks.
  `self::Case` and `self::CONSTANT` read enum cases and `int`/`bool`/enum class
  constants (other constant types refused by name, unknown constants reported
  as class constants rather than enum cases); `static::CONSTANT` is accepted
  only for final classes/constants or enums and otherwise refused because a
  subclass may change it. `self` parameters/returns and `static` returns
  resolve the declaring/using class with strict types. Trait method contracts
  resolve `$this`/`self`/`static` as the class using the trait in discovery,
  domain contract validation/PHPStan and `checkContract()`. `checkContract()`
  generates the receiver object/enum case (mapped receivers through mapping
  constructor/factory), shows it in failures, counts/discards receiver
  construction refusals and shrinks receiver fields as part of the input;
  static methods need no receiver. `contract()` closures take the receiver
  through an explicit named parameter declared with
  `PendingContract::receiver()/withReceiver()` (default `receiver`), refuse
  direct `$this` and parameter collisions, and keep the same fingerprint as
  equivalent attributes. `modelProof()` fails closed for `$this` receiver
  conditions (`unsupported_receiver_in_condition`). README, contracts,
  domain-contracts, evidence, manual, API stability, release notes and tests
  updated.
- Value-object contract support for `checkContract()` (#63): methods taking and
  returning explicitly mapped immutable value objects can now be checked by
  running the real PHP method, with conditions reading mapped fields of
  parameters and results (including nested value objects, enum fields and
  `$this->subtract($left, $right)->minorUnits` result-call field notation). Objects
  are built from generated field values through the constructor or a mapping
  factory (`ValueObjectMappingBuilder::factory(string|Closure)`); mappings can
  name accessor methods per field (`field(..., accessor: 'getter')`,
  `integer/boolean/enum/valueObject(..., accessor: ...)`) so classes with
  private fields/getters work without a wrapper. Constructor/factory-refused
  combinations discard the input (counted in `discardedSamples` and shown as
  readable `constructor/factory refused` entries), failing inputs shrink field
  by field recursively for nested value objects, and user inputs may be mapped
  objects or associative field arrays. `ContractChecker`,
  `MethodContractDiscovery`, `ContractInputGenerator` and
  `ContractEvidenceReporter` accept an optional `ValueObjectMappingRegistry`;
  `checkContract()`/`ContractCheckDefinition`/`PendingContractCheck` expose
  `mapping()`/`mappings()` and named `mappings:`. `modelProof()` fails closed
  for value-object conditions. Constant literal multiplication (`$this->fee($x) * 100
  <= $x * 5`) is supported consistently by the parser, `DeclaredSemantics`,
  domain contract resolver, bounded search, `checkContract()` and Lean
  obligations (`omega` linear arithmetic), while variable-times-variable
  products are rejected fail-closed; README, contracts, domain-contracts,
  domain-types, evidence, manual, API stability, proof audit, troubleshooting
  and release notes document what running the method checks and what it does
  not.
- Method contract postconditions now name the returned value by calling the
  contract method itself with its own parameters in order
  (`#[Ensures('$this->sub($a, $b) === $a - $b')]`, or `self::sub($a, $b)` for a
  static method); the call denotes the result symbolically and does not invoke
  the method again. Conditions are ordinary PHP expressions: every bare call
  (including `sub(...)` and `count(...)`) is refused, only the contract method
  may be called on `$this` (instance) or `self` (static), other names or
  receivers are refused with a diagnostic naming both the called name and the
  method, and a bare call of the method suggests `$this->sub(...)`/`self::sub(...)`;
  calls in `Requires` are refused,
  and `$result` is no longer reserved: a method may have a parameter `$result`,
  which `$result` in conditions refers to. Pest `Ensures` closures take the
  result as their first parameter under any name the method does not use
  (`fn ($r, $a, $b) => $r === $a - $b`) and reject unknown names; attribute and
  closure contracts canonicalize to the same fingerprint. Domain contracts use
  the same notation including field access on call results
  (`$this->subtractSameCurrency($left, $right)->minorUnits`), and model-proof
  result-dependent postconditions continue to fail closed as `unsupported`.
  `Ensures` may call the method with other arguments (`$this->add($a, $b) ===
  $this->add($b, $a)`, nested `$this->normalize($this->normalize($x)) === $this->normalize($x)`,
  `$this->fee($a) <= $this->fee($a + 1)`); those calls run the method again in sampled PHP
  checks, show arguments/result of every canonical and extra call on failure,
  discard inputs whose call arguments violate `Requires` (counted and shown),
  are validated with arity/type checks by domain contracts, and are refused by
  `modelProof()` (no Lean translation). (Issue #62, Part 1 and 2)
- Added `checkContract(Class::class, 'method')` public Pest API: it registers a
  Pest test that generates deterministic seeded inputs meeting `Requires`
  (including `0`, `1`, `-1`, `PHP_INT_MIN`, `PHP_INT_MAX`, literals/bounds from
  `Requires` and `SatisfyingAssignmentSearch` assignments), calls the real PHP
  method and checks `Ensures` on the actual result as sampled `ContractEvidence`
  (never a proof), shrinks the failing input with `WitnessMinimizer` while
  preserving the failure, and shows the seed, minimized failing input, result,
  failed condition/location and every call's arguments/result. Supports `int`,
  `bool`, unit/backed enum and mapped value-object parameters/results with
  strict case validation, chainable `->seed()` / `->withSeed()` /
  `->withInputs()` / `->inputs()` / `->addInput()` / `->input()` options and
  named `seed:`/`inputs:` arguments; exceptions, wrong result types (e.g.
  `float` after overflow), too few inputs satisfying `Requires` and contracts
  without `Ensures` fail/refuse clearly. Added `ContractChecker`,
  `ContractCheckDefinition`, `PendingContractCheck`, `ContractCheckResult`,
  `ContractCheckRefused` and `ContractInputGenerator`. (Issue #62, Part 2)
- Added Laravel Pint (`laravel/pint:^1.33`) with the `per` (PER Coding Style)
  preset in `pint.json`, `composer format` and `composer lint` scripts, a PHP
  8.4 `static-analysis` CI style-check step, and README/CONTRIBUTING/quickstart
  documentation; formatted repository PHP sources, examples and fixtures with
  Pint (generated directories excluded and the intentional same-line closure
  test annotated file-locally).
- Added `satisfiedBy(array $assignments)` to `PendingProof`, `ProofDefinition`
  and `PropertySpecification` for an optional user-supplied candidate assignment
  for property assumptions; it is rechecked by `DeclaredSemantics`, never trusted
  blindly, and excluded from the property identity fingerprint (#45).
- Added `VerificationOutcomeStatus::SpecificationConsistent`
  (`specification_consistent`, a non-proof status) and internal
  `ContractEvidenceReporter::propertyProof()` for self-verification
  typed-property proof reporting. Method-contract `modelProof()` now reports at most specification
  consistency and never claims a PHP method body, returned value or method
  `proven`; result-dependent postconditions require explicit result models,
  which are unsupported in 1.0 and fail closed as `unsupported` (or keep the
  underlying Lean failure status). Reports
  serialize and parse `specification_consistent` only with `passed = false`;
  evidence/docs/API stability/support policy/manual updated, with regression
  tests for both issue rows (#41).
- Root PHPStan configuration (`phpstan.neon`) at level 8 with
  `phpstan/phpstan-strict-rules` over `src`, `bin/pest-formal` and `scripts`,
  wired to `composer analyse` and a dedicated PHP 8.4 CI job; documented the
  development static-analysis command in README, CONTRIBUTING and quickstart.
- Standalone realistic examples `examples/ledger` (Money/Currency value objects,
  attribute and Pest contracts, optional PHPStan rule, Lean accounting and
  replay-split proofs, stateful ledger exploration, duplicate-id mutation and
  CLI report manifest), `examples/checkout` (arithmetic range/divisor safety,
  PHP overflow risk, bounded counterexample search/replay/minimization and
  proofs) and `examples/orders` (exhaustive enum match proofs, terminal
  transition mutation rejection, scenario conformance and a stateful
  property), each with its own Composer manifest/lock, README and tests.
  Added `scripts/verify-examples.php` for metadata checks and clean end-to-end
  example runs, an `examples` CI job, archive exclusions for repository-only
  examples, and a README examples index.

### Changed

- Documented in the README where `#[Requires]` and `#[Ensures]` apply, what checks
  them and what they do not prove.
- Allowed Pest `^5.4` instead of `~5.4.0`, so the plugin installs beside Pest
  5.5. CI runs the clean fixtures on Pest 5.5 with PHP 8.4 and 8.5, and
  `scripts/check-toolchain.php --pest=5.5` checks the resolved series.
- Removed development-machine paths from the package, tests, fixtures and
  documentation (#53). The pre-freeze `Z3Solver::DEFAULT_BINARY` constant and
  its implicit fallback path were removed; Z3 is resolved only from the
  `Z3Solver` constructor argument, `FORMAL_Z3_BINARY` or `z3` on `PATH`.
  Tests and fixture validators resolve Composer through `FORMAL_COMPOSER`,
  `COMPOSER_BINARY` or `PATH`, documentation uses portable commands, and a
  regression test scans tracked files (while dist archive validation scans its
  entries) so a development machine path fails with the offending path.
- Corrected release metadata and documentation for the canonical repository
  `andreapalladiokiv/pest-plugin-formal` on `main` (#55): `composer.json`
  homepage/support/source/docs now point at that repository and its permanent
  `tree/main/docs` URL, while the Composer package/vendor remains
  `sanchous98/pest-plugin-formal` by explicit decision. README, release notes,
  manual, release-candidate, release-checklist, support-policy and API
  stability docs describe `main` and remove obsolete branch and local-commit
  notes; they record that issue #33 was closed prematurely and needs reopening
  because no `v1.0.0` tag, GitHub release or Packagist package exists.

### Fixed

- PR #65 review follow-ups: generated contract inputs now try integer
  boundaries (`PHP_INT_MIN`, `PHP_INT_MAX`, literals from `Requires` and
  `Ensures`) for value-object receiver, parameter and nested fields, and
  `checkContract()` reports PHP integer overflow in object operations as a
  failure. Constructor/factory refusals discard inputs only for deliberate
  `Exception` refusals; PHP `Error`s such as `TypeError` or undefined functions
  are reported as failures. Value-object mappings support real
  `Money\Money` (`moneyphp/money`) through traits that contribute no state,
  private immutable non-readonly properties, static properties ignored,
  canonical decimal-string integer accessors (lossless conversion, non-canonical
  strings rejected) and factories that supply unmapped properties. Unmapped
  constructor parameters with defaults use their defaults while required
  unmapped parameters remain rejected. Checks with fewer than eight
  non-exhaustive checked inputs fail as `unsupported`, finite boolean/enum and
  bounded integer domains derived from `Requires` are detected as exhaustive,
  and bounded deterministic near-accepted-value inputs are generated after
  constructor/factory refusals. Contract closures using `$this` in method calls
  are refused with the receiver-parameter diagnostic; no-constructor receiver
  classes with private default fields are built via reflection. Docs, README,
  PHPStan/Pint and regression tests updated.

- `satisfiedBy()` assignments with unnamed/positional keys (for example
  `satisfiedBy([5])`) or a mix of named and unnamed values now fail closed as
  `invalid_statement`, showing the assignment and explaining that values must
  be keyed by variable name instead of crashing with a `TypeError` (#57).
- Supplying an invalid `->satisfiedBy(...)` assignment now fails the check
  closed as `invalid_statement` instead of being silently ignored and replaced
  by bounded search. The message shows the supplied assignment and the reason
  (does not satisfy the assumptions, missing variable, unknown variable or
  wrong value type); valid assignments are still rechecked by
  `DeclaredSemantics` and remain excluded from the property fingerprint (#50).
- Property satisfiability search now propagates lower and upper integer bounds
  derived from linear inequalities (including offsets and equality-defined
  chains) to prune and order candidate assignments, and prunes tuples that
  violate linear conjuncts before the `DeclaredSemantics` recheck. Satisfiable
  inequality chains such as `0 < $a && $a < $b && ... && $d < $e` and
  `1000 <= $a && $a + 500 <= $b && $b + 500 <= $c` now verify without
  `satisfiedBy()`, while unsuccessful bounded searches stay fast and remain
  deterministic within the assignment budget; impossible assumptions from #38
  and #39 still never verify (#49).
- The Lean driver no longer opens `Lean`, `Elab`, `Command` or `Meta` when
  elaborating the expected proposition from `expect()`/`expectedProposition`:
  it qualifies its own names and elaborates the proposition as a closed `Prop` in
  the root namespace, so user types sharing a name with a Lean internal (for
  example `structure Expr where n : Nat` and `∀ e : Expr, e.n = e.n`) verify
  instead of failing as ambiguous with `Lean.Expr`. Expected-proposition
  elaboration errors are isolated and returned in the structured payload, so an
  unelaboratable proposition is `invalid_statement`, not `process_failure`;
  placeholder/metavariable/sorry rejection and definitional mismatch checks are
  unchanged. Docs now state which names are in scope in `expect()` (#52).
- `ContractReport::assertPassed()` no longer reports a successful property or
  model-only evidence item as the failure when a report has no method-contract
  evidence: an incomplete report now throws `ContractCheckFailed` with
  `evidence = null` and a message stating that the report has no evidence about
  the method itself and naming what can provide it (for example
  `sampledPhpCheck()`). Reports with a real failed evidence item keep the
  existing failure message and evidence payload, and `firstFailure()` still
  returns only genuinely failed evidence (`null` for property/model-only
  reports) (#51).
- CI workflow hardened: top-level `permissions: contents: read`, explicit
  `timeout-minutes` on every job, `actions/checkout` (v4.4.0) and
  `shivammathur/setup-php` (v2) pinned to full commit SHAs with version
  comments, and pinned elan 4.5.0 installed from its release asset with
  SHA-256 verification plus the `lean-toolchain` toolchain through one shared
  `.github/actions/setup-elan` composite action instead of eight unverified
  `curl ... | sh` steps; workflow hardening and branch-protection check-name
  sync are covered by regression tests (#54).
>>>>>>> fix/issues-54
- Property satisfiability search now finds simple satisfying assignments instead
  of returning `satisfiability_unknown`: integer variables defined by linear
  equalities are derived from the remaining variables (for example
  `gross === net + 30 + 7` produces `gross = 1037` for `net = 1000`), and
  candidate tuples are visited in a balanced deterministic order (synchronized
  ranks, single-variable sweeps, diagonal by candidate rank) instead of holding
  early variables at one value until the budget runs out. Both #45 regression
  properties verify with real Lean; `satisfiability_unknown` messages now list
  next steps (`->satisfiedBy(...)`, simplifying assumptions or the opt-in Z3
  adapter), while impossible assumptions from #38/#39 remain fail-closed.
- Lean failure classification no longer searches the text of Lean diagnostics
  that belong to the checked source (or generated driver/expected-proposition
  source), source file paths, command traces or Lake progress lines for
  environment failure phrases. Variable, enum, case, theorem and file names
  such as `killed`, `permission_denied` or `file_system` therefore no longer turn
  `proof_failed` or `verified` property results into `process_failure`, while
  real environment/I/O failures, killed processes and abnormal exits remain
  `process_failure` and are not cached (#46).
- Typed property proof evidence no longer makes `ContractReport` successful for
  a method that always throws: `ContractEvidenceReporter::propertyProof()` is
  now `@internal` (used only by self-verification reporting-policy
  conformance), and `ContractReport::isSuccessful()`/`assertPassed()` require
  at least one successful method-contract evidence item so typed-property
  (`details.claim = typed_property`) and other model-only evidence cannot make
  a contract report successful on their own (#47).
- README quickstart now points `prove('Formal.smoke')->in(...)` at the repository root containing `lean-toolchain` and `lakefile.toml` instead of `lean/`, and a real Lean regression test runs the documented README example so its path, module and expected statement cannot drift (#43).
- Generated Lean enum types/constructors and value-object types/fields now use
  fixed `PestFormalEnum_`/`case_` and `PestFormalValueObject_`/`field_`
  prefixes, so common PHP names (`Type`, `Option`, `Rec`, `rec`, `mk`) no
  longer generate invalid Lean source or collide with recursor declarations.
  Generated source elaboration errors are reported as `elaboration_failed`,
  separately from tactic `proof_failed` results.
- Temporary Lean build failures are no longer cached as failed proofs:
  `LeanRunner` now recognizes Lean source diagnostics for the checked project
  and reports killed processes, I/O/environment errors (such as `no space left
  on device`) and unrecognized build failures as `process_failure`, which is
  never cached and is recomputed after recovery. Cached `proof_failed` results
  preserve `cacheKey`/`cacheHit` metadata.
- Arithmetic safety verification now runs the shared precondition
  satisfiability check: an impossible precondition such as `0 < $a && $a < 0`
  is reported as `contradictory_assumptions` (and never as verified/proven
  contract evidence) instead of vacuously proving `a * b` range obligations.
- Property verification no longer treats a failed, crashed, killed or undecided
  contradiction probe as “no contradiction”: Lean tactic failure is separated
  from process/toolchain/source-elaboration failure, concrete satisfying
  assignments are rechecked by `DeclaredSemantics` before accepting
  satisfiability, and undecided bounded Diophantine assumptions return the new
  fail-closed `satisfiability_unknown` status instead of `verified`.
- Example fixes: the checkout split property now models equal floor-half
  installments and its PHP predicates compare recomputed splitter output with
  the witness `first`/`second` assignments (ambiguous witness assignments are
  model failures, the buggy splitter is still refuted and the correct splitter
  diverges); ledger `TransferPolicy` preconditions now include positive id and
  distinct accounts; ledger Lean proofs model validated snapshot encode/decode
  restoration and real stateful base/preservation invariants; orders stateful
  invariants are proved over the explicit transition model instead of an
  unrelated arithmetic identity; standalone example locks were refreshed
  against root metadata and are validated against package metadata and an
  ancestor git commit without pinning ephemeral HEAD.
- Stable API boundaries now normalize associative-key collections to lists
  again: refund replay/optimized step indexes are zero-based and snapshot/state
  JSON always emits `processed`/`declined` arrays, verification report and proof
  cache details keep `axioms`/`disallowedAxioms`/`diagnostics` as arrays, and
  sampled PHP check sample indexes are zero-based integers. Match arm and match
  expression constructors now reject non-list or mistyped inputs explicitly.
- `ValueObjectValue::of()` reports integer-keyed unknown fields with a
  `DomainDefinitionException` (`Unknown field 0 ...`) instead of a `TypeError`,
  and `ValueObjectLeanGenerator` again accepts its optional backward-compatible
  `ClassSourceLocator` constructor parameter.
- `Z3Solver::resolveBinary()` canonicalizes relative executable paths with
  `realpath()`, so version checks and temporary-directory searches use the same
  absolute binary and cache key.
- Model-proof contract evidence now requires the property conclusion to
  canonically correspond to the contract `Ensures`, requires a non-parameter
  result binding whenever `Ensures` calls the method for its result, and rejects contract
  `Ensures` clauses used as property assumptions; corresponding
  result-independent properties are now reported as `specification_consistent`
  under #41, never as method `proven`.
- Approved translated obligations now compare the extraction's target,
  file/fingerprint and bindings/types against the contract source (and current
  source when supplied), rejecting mismatched extractions instead of proving
  them under another method's contract.
- Value-object mapping validation now rejects classes using traits fail-closed,
  so hidden mutable or unmapped trait state can no longer escape structural
  equality.
- Domain contract resolution no longer falls back to global class or enum names
  for unqualified references inside a namespace; only imports, the declaring
  namespace or an explicit leading backslash resolve names.
- Straight-line extraction now rejects expressions whose inferred type differs
  from the declared return type with a sourced `unsupported_return_type`
  diagnostic.
- Domain contract validation now rejects empty finite-enum `match` clauses and
  treats unresolved non-Boolean clause types as sourced diagnostics in both the
  Pest adapter and PHPStan rule.
- Finite enums, `EnumValue` and `EnumCaseReference` now canonicalize class
  casing via reflection and use lowercase cache keys, avoiding strict enum
  identity mismatches between differently cased references.
- Arithmetic safety evidence now requires the verified report specification
  (name, bindings, expression, precondition) and every obligation result to
  match the supplied explicit specification.
- Method contracts and source locators now resolve attributes and source from
  trait declarations used by a class, including PHPStan-visited trait methods.
- `RefundHistory::fromArray()` now requires the exact `format` and `version`
  fields instead of accepting histories with either field omitted.
- `RefundHistoryConformance` now compares each executed step against the
  canonical path immediately, reporting the earliest divergence instead of a
  later step's exception.
- `StatefulProofReport::resultFor()` no longer hides a failing base obligation
  behind an earlier passing initial state; `resultsFor()` exposes all matching
  results while fail-if-any lookup preserves the existing single-result API.
- `StatefulExplorer` now enforces `maxStates` for initial states as well as
  discovered transitions, marks the report truncated when roots are skipped,
  and still checks invariants on every declared initial state.
- Stateful Lean obligation verification now rejects model sources that collide
  with the generated obligations module, writes generated source after model
  sources, and checks each theorem against the generated closed proposition.
- Parsed verification reports now enforce allowed statuses per evidence kind
  and sampled-check counter semantics, rejecting forged proof verdicts for
  sampled PHP checks, counterexamples and other non-proof evidence.
- Lean declaration checks now retain a valid structured driver payload even when
  Lean exits non-zero, so malformed expected propositions such as `True\njunk`
  are classified as `invalid_statement` instead of `elaboration_failed`.
- Lean expected propositions are written to a temporary file and read byte-for-byte
  by the driver instead of passing through the process environment, so embedded
  NUL bytes can no longer truncate `True\0junk` into `True`.
- Duplicate identical Pest/attribute method-contract clauses are collapsed
  before equivalence checks, so a repeated constraint no longer falsely raises
  `ConflictingContractDeclaration`; conflicting clauses still fail closed.
- Counterexample replay text and JSON output now format enum witnesses with
  their class and case (`App\Mode::Live`) and no longer crash when serializing
  unbacked enums.
- Arithmetic safety range obligations for bounded non-negative multiplication
  now generate explicit interval proof steps using `Int.mul_le_mul_*` lemmas
  instead of relying on linear `omega` alone; unsupported nonlinear intervals
  still fall back to `omega` and fail closed.
- Packaging now excludes vendor/build/tests/scratch paths via
  `composer archive` configuration and `.gitattributes`; the real dist zip
  ships `lean/`, `lakefile.toml`, `lean-toolchain`, runtime fixtures,
  `examples/manual` and scripts, and release validation installs the actual
  `composer archive` output.
- `ScenarioExporter` and `SelfVerificationExporter` build their Lean model
  modules before running from a clean installed package without `.lake` output.
- The 1.0 manual now uses the literal `lean/lean/Manual.lean` layout, ships
  self-contained `examples/manual` files and defines all variables/classes in
  its examples; path and dist manual validation are both exercised.
- Pest is constrained to the tested `~5.4.0` series across the package,
  fixtures and docs, with `scripts/check-toolchain.php` asserting the resolved
  Pest 5.4.x and pinned Lean 4.37.1 pair.
- Boolean property obligations now use sound propositional simplification before
  `omega`, so Boolean tautologies prove and literal/Boolean contradictions reach
  the contradiction probe instead of failing as `proof_failed`.
- Self-verification reporting now preserves the requested declaration and
  proposition, rejects complete evidence for an unrelated property request,
  models bounded-search `refuted`/`timeout`/unknown outcomes truthfully, and
  aligns Lean fixture name sanitization for underscore/collision-prone bindings.
- Self-verification reporting now also checks generated property identity
  before freshness/axioms, maps every search-only outcome (`refuted`,
  `unknown`, `timeout`, `invalid_specification`), and conformance samples
  cover mismatched property identities and all search-only outcomes.
- Empty finite enum domains are rejected as invalid specifications instead of
  vacuously yielding `contradictory_assumptions`.
- Z3-dependent tests skip explicitly with a reason when pinned Z3 is absent
  (instead of silently passing), solver-absent behavior is covered, and
  Lean-dependent tests are grouped `lean` so `composer test:unit` genuinely
  excludes them.
- Release metadata drops the explicit `composer.json` `version` warning and
  points homepage/support/source/docs URLs at the canonical repository
  `andreapalladiokiv/pest-plugin-formal` on `main` while retaining Composer
  vendor `sanchous98`; tag/publication status and the premature #33 closure
  are stated accurately.

## [1.0.0] - 2026-12-21 (prepared; NOT TAGGED OR PUBLISHED)

First stable 1.0 release candidate prepared and verified locally. No `v1.0.0`
git tag or registry/Packagist publication has been performed; release
authorization, ownership/visibility/registry and credentials remain blockers
recorded in [docs/release-checklist.md](docs/release-checklist.md). This entry
includes the cumulative 1.0.0-RC.1 surface below plus:

### Added

- 1.0 manual and support policy (#32): published `docs/manual.md`,
  `docs/support-policy.md`, `docs/troubleshooting.md` and `CONTRIBUTING.md`;
  reviewed MIT license/package metadata and listed experimental features
  separately; added clean `fixtures/manual` validation covering installation,
  first proof, counterexample replay and conformance, run by
  `tests/Feature/ManualFixtureTest.php` and CI.
- Proof-claims and trusted-computing-base audit (#31): documented every
  success-emitting path, its evidence, assumptions, axiom dependencies and
  translation limits in [docs/proof-audit.md](docs/proof-audit.md), added
  adversarial fixtures/tests for vacuous assumptions, mismatched declarations,
  stale artifacts and unsupported syntax, and recorded #34 self-verification
  and isolated CI check results.
- Self-verification (#34): independent Lean reference semantics for the
  supported integer/Boolean expression fragment, structural-induction
  translation-preservation proofs (including assumptions and implication), a
  sound proof-reporting policy model, sampled PHP conformance through the
  `Pest\Formal\SelfVerification` API, red-test mutations for reversed
  comparisons, timeout-as-proven and skipped required theorems, and an
  independent CI manifest check with pinned Lean in a clean build
  ([docs/self-verification.md](docs/self-verification.md)).
- Release preparation (#33): draft [RELEASE_NOTES.md](RELEASE_NOTES.md),
  [docs/release-checklist.md](docs/release-checklist.md) with explicit BLOCKED
  tag/publication status, candidate version `1.0.0` supplied through path
  repository options/dist metadata, and `fixtures/release-1.0/validate.php`
  verifying the candidate from a path repository and real `composer archive`
  dist zip archive in clean fixtures with proof, conformance, replay and
  default-path stable API smoke tests.

### Fixed

- Contract evidence reporting no longer reports `proven` for malformed or
  mismatched verification results; `VerificationResult::isVerified()` now
  requires matching theorem evidence; cached proof artifacts are validated
  against the current request and axiom policy; unsupported property syntax is
  classified as `invalid_specification` in reports; empty/partial conformance
  counts no longer report success.

### Changed

- Composer package metadata identifies package `sanchous98/pest-plugin-formal`
  (vendor retained by explicit decision), MIT license and canonical
  `andreapalladiokiv/pest-plugin-formal` homepage/support/source/docs links on
  `main`; the release-candidate validation script validates the current
  `1.0.0` candidate via path-repository options.
- `RELEASE_NOTES.md`, `docs/release-checklist.md` and this changelog record the
  release decisions and unresolved blockers without creating a tag or
  publishing.

### Deferred / Known limitations

- Automatic PHP source translation is **no-go** for 1.0 (ADR 0001); source
  extraction remains experimental and never produces proof evidence.
- Z3 support is opt-in experimental and never required by Composer or CI.
- Packagist/registry publication, GitHub release and `v1.0.0` tagging are
  **BLOCKED** pending maintainer authorization, owner/visibility/registry
  decision and credentials
  ([docs/release-checklist.md](docs/release-checklist.md)); GitHub issue #33
  was closed prematurely and needs reopening.
- Self-verification model/PHP gaps and trusted-computing-base limits are
  documented in [docs/self-verification.md](docs/self-verification.md) and
  [docs/proof-audit.md](docs/proof-audit.md).

## [1.0.0-RC.1] - 2026-12-21

First release candidate freezing the 1.0 public surface. Not yet published to
Packagist; validate from the path repository as described in
[docs/release-candidate.md](docs/release-candidate.md).

### Added

- Typed property DSL (`prove()->forAll()->assuming()->that()`), deterministic
  hygienic Lean obligations, contradictory-assumption detection and explicit
  axiom policy enforcement.
- Bounded Lean process runner with paths-with-spaces support, timeouts and
  process-group cleanup; governance source locations and diagnostics.
- Content-addressed proof cache keyed by source, transitive imports, toolchain,
  options and axiom policy, with checksummed atomic writes, per-key locking,
  cancellation recovery and project-scoped parallel-worker isolation
  ([docs/caching.md](docs/caching.md)).
- Versioned JSON verification report (`pest-formal-report` v1), check manifest
  (`pest-formal-checks` v1), replay hints, required/optional check policy and
  stable CLI exit codes `0`/`1`/`2`/`3` ([docs/reports.md](docs/reports.md)).
- Clean PHP 8.4/8.5 + Pest 5.4 + Lean 4.37.1 compatibility fixture matrix,
  including filtered and `--parallel` runs ([docs/compatibility.md](docs/compatibility.md)).
- Refund executable model, deterministic scenarios, replayable conformance
  checks, stateful command/event/obligation helpers, snapshot/optimized replay
  equivalence, history shrinking and standalone `examples/refund`.
- Contract declarations/attributes, source-mapped evidence reporting (model
  proofs, experimental translated evidence, sampled PHP checks), immutable
  value-object mappings, domain contract validation and optional PHPStan rule.
- Counterexample search/minimization/replay, versioned witness format v1 and
  opt-in pinned Z3 adapter (experimental).
- PHP 8.4 arithmetic outcome model, range/valid-divisor safety obligations and
  deterministic boundary differential suite with replayable discrepancies.
- Public API stability classification ([docs/api-stability.md](docs/api-stability.md))
  and release-candidate validation script/fixture.

### Changed

- Composer package metadata now identifies version `1.0.0-RC.1`, package
  `sanchous98/pest-plugin-formal` and MIT license while remaining installable
  through path repositories.
- Proof verification results include optional cache key / cache-hit metadata;
  existing `describe()` output and verification semantics are preserved.
- CLI `verify` uses ECS-style stable text headings and versioned JSON output;
  `replay`/`minimize` keep their previous behavior and share documented exit
  codes.

### Deferred / Known limitations

- Automatic PHP source translation is **no-go** for 1.0 (ADR 0001); source
  extraction remains experimental and never produces proof evidence.
- Z3 support is opt-in experimental and never required by Composer or CI.
- Packagist publication is deferred to #33; proof-audit/support-policy items
  #31/#32 remain release blockers listed in
  [docs/release-candidate.md](docs/release-candidate.md); #34
  self-verification is documented in [docs/self-verification.md](docs/self-verification.md).
