---
name: contributing-provider-pins
description: Use when upgrading pinned Mago, mago-symfony-wiring, Serena, or Playwright provider versions in xormania/symfony-dev.
---

# Upgrade pinned provider versions

Follow [AGENTS.md](../../../AGENTS.md) and [CONTRIBUTING.md](../../../CONTRIBUTING.md#exact-provider-pins).

## Procedure

1. Keep native Composer pins and container image pins aligned in a single change:
   - `composer.json` and `composer.lock` (`carthage-software/mago`, `byte-kitsune/mago-symfony-wiring`)
   - `resources/mago/Dockerfile` and `resources/mago/serena/Dockerfile`
   - `src/Preparation/PreparationSnapshot.php` (`REQUIREMENTS`)
   - `bin/symfony-dev-mago` and `bin/symfony-dev-browser` (default image tags)
   - `dev/app/composer.lock` (if consumer lockfile metadata changes)
2. Regenerate `OPERATIONS.md` and `docs/CONFIGURATION.md` with `composer run docs:generate`.
3. Verify `python3 tools/validate-composer.py`, `composer run docs:check`, `composer test`, and
   `python3 -m unittest discover -s dev/tests -p 'test_*.py'`.
4. Let the container provider workflows (`Mago providers`, `Serena arm64`, `Browser provider`) pass on the PR
   before merge.
