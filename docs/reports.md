# Versioned CI reports, manifests and exit codes

`vendor/bin/pest-formal verify` runs declarative checks and emits a versioned
JSON report suitable for CI, logs and archival. The report API lives in
`Pest\Formal\Report\VerificationReport` / `VerificationReportRunner`.

## Report schema v1

Schema name: `pest-formal-report`; version: `1`.

```json
{
  "schema": "pest-formal-report",
  "version": 1,
  "status": "passed",
  "exitCode": 0,
  "summary": {
    "total": 2,
    "passed": 1,
    "failed": 1,
    "requiredTotal": 1,
    "requiredPassed": 1,
    "requiredFailed": 0,
    "optionalTotal": 1,
    "optionalPassed": 0,
    "optionalFailed": 1
  },
  "selection": {"manifest": "/abs/checks.json", "filter": "optional"},
  "error": null,
  "checks": [
    {
      "id": "complete",
      "name": "Verification complete",
      "required": true,
      "status": "verified",
      "passed": true,
      "evidenceKind": "lean_proof",
      "evidenceKindDescription": "named Lean theorem or generated proof obligation",
      "locations": [
        {"file": "/path/Broken.lean", "line": 4, "column": 2, "endLine": null, "endColumn": null, "formatted": "/path/Broken.lean:4:2"}
      ],
      "diagnostics": [
        {"severity": "error", "message": "unsolved goals", "location": {"file": "/path/Broken.lean", "line": 4, "column": 2, "endLine": null, "endColumn": null, "formatted": "/path/Broken.lean:4:2"}, "raw": "Broken.lean:4:2: error: unsolved goals"}
      ],
      "replay": {
        "command": "vendor/bin/pest-formal verify --manifest='/abs/checks.json' --filter='complete'",
        "hint": "Re-run with the same manifest, options and content-addressed cache."
      },
      "message": "...",
      "details": {"module": "Demo", "declaration": "Demo.cap", "cacheKey": "...", "cacheHit": false}
    }
  ]
}
```

Stable fields:

- `schema`/`version` identify the format; `VerificationReport::fromJson()`
  rejects an unknown schema or version instead of guessing.
- `status` is `passed`, `failed`, `empty` or `error`; `exitCode` mirrors the
  process exit code.
- `summary` distinguishes required from optional totals and failures.
- Every `checks[]` entry has `evidenceKind`, `locations`, `diagnostics` and
  `replay` (command plus hint). Evidence kinds are `lean_proof`, `model_proof`,
  `translated_obligation`, `sampled_php_check`, `counterexample`, `conformance`
  and `domain_contract`; report details are encoded by `ReportCheck` and never
  upgrade sampled or experimental evidence to a proof. Model-evidence statuses
  include `specification_consistent`, which is accepted only with
  `passed = false`; contract model evidence never claims a PHP method body or
  result was verified and cannot be serialized as a passing `proven` verdict.
  `ContractReport` success likewise requires at least one successful
  method-contract evidence item: typed-property proofs (`@internal
  propertyProof()`) and other model-only evidence cannot make a contract report
  successful on their own.
- `selection` records the manifest path and optional filter; `error` is set for
  usage/manifest errors or an empty selection.
- Report output is deterministic (no timestamps) so identical runs diff cleanly.
  Evidence collections such as `locations`, `diagnostics`, inspection `axioms`
  and `disallowedAxioms` are normalized to JSON arrays even when supplied with
  associative PHP keys.

`ReportCheck::fromVerificationResult()` and
`ReportCheck::fromContractEvidence()` adapt Lean verification results and
contract evidence to the same report entry shape.

## Check manifest v1

Schema name: `pest-formal-checks`; version: `1`.

```json
{
  "schema": "pest-formal-checks",
  "version": 1,
  "checks": [
    {
      "id": "demo-cap",
      "name": "Demo.cap",
      "required": true,
      "kind": "theorem",
      "project": "lean",
      "module": "Demo",
      "declaration": "Demo.cap",
      "expect": "2 + 2 = 4",
      "timeout": 120,
      "allowedAxioms": ["propext", "Classical.choice", "Quot.sound"],
      "leanBinary": "lean",
      "lakeBinary": "lake",
      "environment": {},
      "replay": "vendor/bin/pest --filter=Demo.cap"
    },
    {
      "id": "property",
      "required": false,
      "kind": "property",
      "spec": "property.php",
      "timeout": 60
    }
  ]
}
```

Paths are resolved relative to the manifest file (absolute paths are accepted).
`required` defaults to `true`; `kind` defaults to `theorem`. Property checks
require `spec`, a PHP file returning a `Pest\Formal\Dsl\PropertySpecification`,
and optionally `leanToolchain`. Duplicate ids, unknown kinds, non-positive
timeouts, missing project directories/spec files and malformed JSON are usage
errors (exit `2`).

## CLI

```bash
vendor/bin/pest-formal verify --manifest=checks.json
vendor/bin/pest-formal verify --manifest=checks.json --filter=demo-cap --json
vendor/bin/pest-formal verify --manifest=checks.json --json --output=build/report.json
vendor/bin/pest-formal verify --manifest=checks.json --cache-dir=.formal-cache --no-cache
```

Options: `--manifest=<file>` (required), `--filter=<text>` (case-insensitive
substring of check id/name), `--json`, `--output=<file>` (always writes JSON),
`--cache-dir=<dir>` and `--no-cache`.

Without `--json`, text output starts with stable lines:

```
Report schema: pest-formal-report v1
Status: passed
Exit code: 0 (all required checks verified)
Summary: total=2 passed=1 failed=1 requiredFailed=0 optionalFailed=1
```

Each check prints `PASS`/`FAIL`, id/name, required/optional, status, evidence
kind, message, locations, diagnostics and replay command.

## Exit codes

| Code | Meaning | When |
| --- | --- | --- |
| `0` | Success | All required checks verified; optional failures are reported but do not fail the run. For `replay`/`minimize`: witness confirmed `refuted`. |
| `1` | Verification failure | At least one required check failed, including proof failure, missing declaration, missing toolchain (`missing_toolchain`), timeout (`timeout`) or unsupported/invalid input. For `replay`/`minimize`: stale/invalid/divergent/non-refuting witness. |
| `2` | Usage/config error | Missing or invalid CLI options, malformed/missing manifest, invalid check definition, unreadable report output path or unreadable spec/witness files. With `--json`, `verify` emits a versioned report with `status: error`. |
| `3` | Empty selection | The manifest has zero checks or `--filter` matched none. Fails closed so a misconfigured CI selection cannot look green. |

Examples covered by `tests/Feature/VerificationCliTest.php` and
`tests/Feature/VerificationReportTest.php`: required passing + optional failing
(`0`), required failing with source diagnostics (`1`), missing toolchain (`1`),
timeout (`1`), empty selection (`3`) and invalid manifest (`2`).

## Consuming reports in CI

```bash
vendor/bin/pest-formal verify --manifest=ci-checks.json --json --output=build/verification-report.json
status=$?
# fail closed on status 1/2/3; upload build/verification-report.json as an artifact
```

For core Pest proofs, `prove()` remains a normal Pest test and a failing proof
still produces Pest's own non-zero exit code; the CLI report is the aggregate CI
entry point for multi-check runs, required/optional policy and machine-readable
results. Experimental Z3 and source-extraction paths never change these exit
codes because they are reported as experimental/unsupported evidence.
