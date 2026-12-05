# Repository release gates

The active `main` ruleset
[28813323](https://github.com/xormania/symfony-dev/rules/28813323) protects the default branch.
The source change that introduces `checks` and `attribution-policy` cannot make external contexts
required by itself; a repository administrator must require them in the ruleset after each context has
produced a real run on a pull request.

The stable checks to require alongside `CodeQL` are:

- `checks` — the aggregate result of `.github/workflows/ci.yml` (`lint`, `test` highest and lowest,
  `harness`, and `archive-consumer`).
- `attribution-policy` — the full reachable-history and pull-request metadata audit published by
  `.github/workflows/attribution.yml`.

Both checks run on every pull request, and their context names do not depend on PHP or matrix size. Keep
these context names stable when changing individual job structure. Select GitHub Actions as the expected
source in the settings UI after each has produced a real run.

## Trusted attribution audit and `pull_request_target`

`.github/workflows/attribution.yml` is base-controlled: it checks out only the trusted default branch,
traverses author, committer, message, and parent metadata for the exact proposed head commit through
GitHub's authenticated Git commits API, and stops at the fully audited local default-branch history. It
accepts both 40-character SHA-1 and 64-character SHA-256 commit hashes. No proposed Git objects enter the local Git database, and proposed trees and blobs
are never downloaded, checked out, or executed.

This public repository must explicitly allow `.github/workflows/attribution.yml` to use the
`pull_request_target` event in its Actions execution policy before GitHub's default block takes effect.
The workflow grants only `contents: read` and `checks: write` to publish the `attribution-policy` check
run on the exact proposed head SHA. Do not mark `attribution-policy` required in ruleset `28813323`
until both the Actions execution policy and a real pull-request check run have been verified.

The live GitHub Actions app ID is `15368` (`github-actions`). Binding required status checks to that
integration ID prevents arbitrary third-party status publishers from satisfying the context, while
keeping existing contexts (such as `CodeQL`) and their source IDs unchanged. Note that app ID `15368`
identifies the GitHub Actions app rather than a single workflow file; on a user-owned repository, treat
this as a strong accidental-change guard rather than an adversarially unspoofable boundary against
another same-repository workflow with write permissions.

Because the check attaches to the proposed head commit, it cannot inspect a merge or squash commit whose
message is edited in the GitHub merge dialog after the check runs. Pull-request title and body edits also
keep the same head SHA; the `edited` trigger schedules a fresh audit, and the daily scheduled full-history
audit detects anything that reaches `main` despite pre-merge checks. Review final merge text and consider
native ruleset commit-metadata rules in evaluate mode first as defense in depth.

## Reviewable ruleset update commands

An administrator can configure ruleset `28813323` in the GitHub UI or prepare a reviewable REST payload
while preserving `CodeQL` and all other observed rules:

```sh
mkdir -p out/admin
# Fetch the live ruleset at review time; never reuse a stale snapshot.
gh api repos/xormania/symfony-dev/rulesets/28813323 > out/admin/main-ruleset-observed.json

# Replace PR_HEAD_SHA with the reviewed PR's exact head SHA and verify app ID 15368 (github-actions).
gh api repos/xormania/symfony-dev/commits/PR_HEAD_SHA/check-runs \
  --jq '.check_runs[] | select(.name == "checks" or .name == "attribution-policy" or (.name | startswith("CodeQL"))) | {name, app_id: .app.id, app_slug: .app.slug, status, conclusion}'

python3 - <<'PY'
import json
from pathlib import Path

folder = Path("out/admin")
observed = json.loads((folder / "main-ruleset-observed.json").read_text())
allowed = {"name", "target", "enforcement", "conditions", "rules", "bypass_actors"}
proposal = {key: value for key, value in observed.items() if key in allowed}
status_rules = [rule for rule in proposal["rules"] if rule["type"] == "required_status_checks"]
if len(status_rules) != 1:
    raise SystemExit("Current ruleset structure changed; inspect it before editing")
checks = status_rules[0]["parameters"]["required_status_checks"]
existing = {check["context"] for check in checks}
for context in ("checks", "attribution-policy"):
    if context not in existing:
        checks.append({"context": context, "integration_id": 15368})
(folder / "main-ruleset-proposed.json").write_text(json.dumps(proposal, indent=2) + "\n")
PY

diff -u out/admin/main-ruleset-observed.json out/admin/main-ruleset-proposed.json || true
```

After reviewing the diff and confirming real pull-request runs report `app_id: 15368` (`github-actions`)
for both `checks` and `attribution-policy` alongside `CodeQL`, apply the update:

```sh
gh api --method PUT repos/xormania/symfony-dev/rulesets/28813323 \
  --input out/admin/main-ruleset-proposed.json
```

Re-read the ruleset after applying and verify the expected check sources in the UI. Keep `out/` untracked
and never commit admin snapshots.

Official references:
- [Update a repository ruleset (REST)](https://docs.github.com/en/rest/repos/rules#update-a-repository-ruleset)
- [Required status checks](https://docs.github.com/en/repositories/configuring-branches-and-merges-in-your-repository/managing-protected-branches/about-protected-branches#require-status-checks-before-merging)
- [Troubleshooting rulesets](https://docs.github.com/en/repositories/configuring-branches-and-merges-in-your-repository/managing-rulesets/troubleshooting-rules)
- [Commit metadata restrictions](https://docs.github.com/en/repositories/configuring-branches-and-merges-in-your-repository/managing-rulesets/creating-rulesets-for-a-repository#using-regular-expressions-for-commit-metadata)
- [Secure `pull_request_target` use](https://docs.github.com/en/actions/reference/security/securely-using-pull_request_target)
