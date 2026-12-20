# Repository release gates

The active `main` ruleset
[28813323](https://github.com/minspec/symple/rules/28813323) protects the default branch.

The stable status contexts required on `main` are:

- `checks` (GitHub Actions, app ID `15368`) — the aggregate result of `.github/workflows/ci.yml`
  (`verify` running lint, docs, archive, bloat-check, attribution audit, PHPUnit highest/lowest,
  website build/tests, and Python suites; plus conditional `archive-consumer`).
- `CodeQL` — static security analysis for `actions`, `javascript-typescript`, and `python`.

Keep the `checks` and `CodeQL` context names stable when changing individual job structure. Do not
require path-filtered provider or container workflows (`Browser provider`, `Development images`,
`Mago providers`) directly in the ruleset, since pull requests outside their path filters skip them.

Because `CI` checks the proposed pull request metadata and reachable commit history before
merge, review any merge or squash commit message edited in the GitHub merge dialog; the
weekly scheduled `CI` run on `main` also audits reachable default-branch history.

An administrator can configure ruleset `28813323` in the GitHub UI or inspect it via the
REST API:

```sh
gh api repos/minspec/symple/rulesets/28813323
```

Official references:
- [Update a repository ruleset (REST)](https://docs.github.com/en/rest/repos/rules#update-a-repository-ruleset)
- [Required status checks](https://docs.github.com/en/repositories/configuring-branches-and-merges-in-your-repository/managing-protected-branches/about-protected-branches#require-status-checks-before-merging)
- [Troubleshooting rulesets](https://docs.github.com/en/repositories/configuring-branches-and-merges-in-your-repository/managing-rulesets/troubleshooting-rules)
