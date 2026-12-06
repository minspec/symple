---
name: contributing-release-pr
description: Use when drafting, updating, or finalizing a release/X.Y.Z pull request into main for xormania/php-xor.
---

# Draft a release pull request

Follow [AGENTS.md](../../../AGENTS.md), [CONTRIBUTING.md](../../../CONTRIBUTING.md#releases), and
[`contributing-release`](../contributing-release/SKILL.md). Regular feature and fix PRs leave `CHANGELOG.md`
untouched; the release PR writes the `## [X.Y.Z]` section once right before merge to avoid conflicts.

## Procedure

1. **Confirm the target version (`X.Y.Z`) with the maintainer.** Never invent a version number or tag format
   (bare `X.Y.Z`, no `v` prefix).
2. **Create or update the release branch off `main`:**
   - Branch `release/X.Y.Z` from `origin/main`.
   - Open a **Draft** pull request titled `Release X.Y.Z` targeting `main` (keep feature, fix, and Dependabot PRs
     targeting `release/X.Y.Z` while the release is in progress).
3. **Draft the single release commit last (`chore(release): X.Y.Z`):**
   - Review all changes since the previous tag (`git log --first-parent --oneline <prev>..HEAD`, or `git log --oneline`
     for `0.1.0`) and merged PRs (`gh pr list --state merged`).
   - Move/summarize entries into `## [X.Y.Z] - YYYY-MM-DD` under a fresh `## [Unreleased]` heading in `CHANGELOG.md`
     using Keep a Changelog categories (`Added`, `Changed`, `Deprecated`, `Removed`, `Fixed`, `Security`), and update
     the compare links at the bottom of `CHANGELOG.md`.
   - Use the authorized human Git identity; include zero AI/model/provider/harness attribution and zero unallowlisted
     `@` mentions.
4. **Run local release verification before pushing:**
   - `composer run docs:check`
   - `python3 tools/validate-composer.py`
   - `composer test`
   - `website/vendor/bin/phpunit -c website/phpunit.xml.dist` and
     `php website/bin/build --output=/tmp/site --base-path=/php-xor --release=X.Y.Z --commit="$(git rev-parse HEAD)" --check-links`
   - `python3 -m unittest discover -s tests`
   - `python3 tools/audit-uv-lock.py resources/mago/serena/uv.lock`
   - `python3 tools/check-package.py --consumer --target-version X.Y.Z`
   - `scripts/release-plan.sh --dry-run --ref HEAD --expect X.Y.Z`
   - `python3 scripts/check_attribution.py --audit --head HEAD`
5. **Update the Draft PR description** with:
   - Summary of changes included in `X.Y.Z`,
   - Exact output of `scripts/release-plan.sh --dry-run --ref HEAD --expect X.Y.Z`,
   - Verification results (noting any checks delegated to CI),
   - Post-merge reminder: merging to `main` runs `CI` -> `Release` (archive check, tag `X.Y.Z`, GitHub Release,
     Packagist auto-sync) -> `Pages` (`https://xormania.github.io/php-xor/`).
6. **Keep the PR in Draft** until the maintainer asks to mark it ready. Never approve or merge your own PR.
