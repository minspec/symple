---
name: contributing-commit
description: Use before committing a change or opening, stacking, or updating a pull request in xormania/symfony-dev.
---

# Commit and open a pull request

Follow [AGENTS.md](../../../AGENTS.md) and [CONTRIBUTING.md](../../../CONTRIBUTING.md).

## Procedure

1. Verify the Git author and committer identity authorized for this checkout.
2. Work in an isolated branch worktree named `type/short-topic` targeting `main` (or the parent branch when stacking).
3. Use `type(scope): verb and outcome` (at most 72 characters) for commit and pull request titles.
4. Keep generated docs in the same commit as their source (`composer run docs:generate` for `OPERATIONS.md` and
   `docs/CONFIGURATION.md`) and keep `dev/app/composer.lock` synced when root `composer.json` metadata changes.
5. Run the checks selected by `contributing-run-tests`.
6. After committing, re-run committed-tree checks (`python3 tools/check-package.py` and
   `python3 scripts/check_attribution.py --audit --head HEAD`) and verify `git status` is clean.
7. Open pull requests as drafts with exact verification results and zero AI/model/provider attribution in
   commit metadata, branch names, or PR text.
8. Never approve or merge your own pull request.
