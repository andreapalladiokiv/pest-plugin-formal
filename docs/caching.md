# Proof caching and parallel isolation

Named theorem and property verifications are cached as content-addressed
artifacts. A cache hit returns the complete recorded verification result
(status, declaration inspection, axioms, diagnostics and message) without
starting Lake or Lean. The cache is enabled by default and stored under
`.formal-cache/` in the current working directory.

## What the key covers

`Pest\Formal\Cache\ProofInputFingerprint` computes a SHA-256 key over:

- the requested declaration, module and expected proposition;
- the full transitive local import closure starting at the requested module
  (module name, relative path and SHA-256 of every reachable `.lean` file);
- the `lean-toolchain` contents, `lakefile.toml`/`lakefile.lean` hashes and the
  resolved Lean and Lake executable fingerprints;
- options (timeout, binary names, explicit environment) and the sorted axiom
  allowlist used for the decision (`sorryAx` is always reserved).

Toolchain-provided imports (`Init`, `Std`, `Lean`, `Lake`) are recorded
separately and invalidate with the toolchain fingerprint. Any other import must
resolve to a readable local or `.lake/packages` source file.

## Incomplete inputs disable reuse

If any input cannot be established unambiguously — missing project directory,
missing `lean-toolchain`, missing lakefile, unresolved source or import,
unreadable source file, or unresolvable Lean/Lake executable — the fingerprint
is marked incomplete and the cache is bypassed completely: no lookup and no
write occurs. Timeouts, missing toolchains, process failures and
`satisfiability_unknown` are never stored, so transient environment failures
cannot become stale proof evidence. Elaboration failures are cached only when
they carry Lean error diagnostics for source files in the checked project;
killed processes, I/O or environment errors (for example `no space left on
device`) and unrecognized build failures are reported as `process_failure`,
not `elaboration_failed`/`proof_failed`, and are recomputed on the next run.
Environment-failure detection only inspects process output outside Lean
diagnostics for the checked source, command traces and source paths, so user
identifiers or file names cannot change the classification.
Cached `proof_failed` results retain their `cacheKey` and `cacheHit` metadata.

## Atomic writes, checksums and locking

Artifacts live at
`.formal-cache/v1/lean-proof/<key[0:2]>/<key>.json` and are JSON envelopes with
a schema name, version, namespace, key, payload and payload hash. Readers
reject truncated files, malformed JSON and checksum mismatches. Writers:

1. take an exclusive advisory `flock` on
   `.formal-cache/locks/lean-proof/<key>.lock` (opened close-on-exec so child
   Lean processes cannot keep a cancelled writer's lock alive);
2. re-check the artifact while holding the lock, so simultaneous workers for
   the same key compute the proof once and the rest reuse the completed result;
3. write to a unique temporary file in the artifact directory, flush and
   `fsync`, then rename atomically into place;
4. delete orphaned temporary files from an interrupted writer when the key is
   next written.

If a worker is cancelled or killed during computation, its lock is released by
the kernel, no final artifact is written, and the next worker recomputes. A
corrupt or partial final artifact is treated as a miss and replaced atomically;
readers never observe cross-run contamination. Different keys use independent
locks and can be computed concurrently in one cache directory.

## Parallel Pest workers

Pest `--parallel` workers each invoke the same Lean project. In addition to
independent temporary driver directories per Lean run, `LeanRunner` takes a
project-scoped advisory lock around Lake build and inspection so concurrent
workers do not race on the shared `.lake` build tree. Different projects lock
independently. Cache artifacts are keyed by content, so a warm worker picks up
another worker's completed proof without invoking Lean at all.

Environment controls:

- `PEST_FORMAL_CACHE_DIR=/path/to/cache` — use an explicit shared cache;
- `PEST_FORMAL_DISABLE_CACHE=1` — disable reads and writes;
- `TheoremVerifier::verify(..., cacheDirectory: ..., cacheEnabled: ...)` and
  `PropertyVerifier::verify(..., cacheDirectory: ..., cacheEnabled: ...)` —
  per-call overrides used by tests and tools.

## Cold versus warm measurement

`fixtures/proof-cache/measure.php` verifies a three-module Lean project with
real Lean, then repeats the same verification five times with a warm cache:

```bash
php fixtures/proof-cache/measure.php
```

Recorded on the pinned development container (PHP 8.4, Lean `v4.37.1`):

| Run | Time | Notes |
| --- | --- | --- |
| Cold | ~2.07 s | Copies project without `.lake`, invokes Lake/Lean, stores one artifact |
| Warm (5 runs) | ~0.0002 s average | Cache hit; no Lake/Lean process started |

The exact timings depend on hardware and toolchain cache state; the acceptance
test asserts warm < cold and warm < 0.25 s while also checking cache hits.
`tests/Feature/ProofCacheTest.php` additionally mutates the transitive
`CacheLeaf.lean` import to `sorry` and verifies that the root proof misses the
old verified artifact and returns `disallowed_axiom` with a new key.
