#!/usr/bin/env bash
set -euo pipefail

# Configure required CI checks for the repository's main branch.
# Requires a GitHub token with admin permission on the repository.
# The script refuses to guess: without admin permission GitHub rejects the
# request and it must be run by a repository administrator instead.

repo="${1:-andreapalladiokiv/pest-plugin-formal}"
branch="${2:-main}"
gh_bin="${GH_BIN:-gh}"

admin="$("$gh_bin" api "repos/${repo}" --jq '.permissions.admin')"

if [ "$admin" != "true" ]; then
    echo "Cannot configure branch protection for ${repo}:${branch}: current gh token has admin=${admin} (read-only pull permission cannot modify branch protection)." >&2
    echo "Ask a repository administrator to run: $0 ${repo} ${branch}" >&2
    exit 1
fi

"$gh_bin" api --method PUT "repos/${repo}/branches/${branch}/protection" --input - <<'JSON'
{
  "required_status_checks": {
    "strict": true,
    "contexts": [
      "Lint GitHub Actions workflow",
      "PHP 8.4 + Lean smoke tests",
      "PHP 8.4 PHPStan level 8 with strict rules",
      "Independent Lean self-verification manifest (clean build, no plugin/cache)",
      "Clean Pest 5 consumer fixture",
      "Green and red quickstart fixtures",
      "PHP conformance against Lean refund scenarios",
      "Standalone refund history example and mutation detection",
      "PHP integer differential suite",
      "Domain contract validation with Pest and optional PHPStan",
      "Standalone examples (clean installs, Lean, PHPStan, mutations)",
      "PHP 8.4 / Pest 5.4 / Lean v4.37.1 clean fixtures",
      "PHP 8.5 / Pest 5.4 / Lean v4.37.1 clean fixtures",
      "PHP 8.4 / Pest 5.5 / Lean v4.37.1 clean fixtures",
      "PHP 8.5 / Pest 5.5 / Lean v4.37.1 clean fixtures",
      "Validate prepared 1.0.0 from path and real composer dist archive",
      "Validate current 1.0.0 candidate in fresh Composer projects"
    ]
  },
  "enforce_admins": true,
  "required_pull_request_reviews": null,
  "restrictions": null
}
JSON
