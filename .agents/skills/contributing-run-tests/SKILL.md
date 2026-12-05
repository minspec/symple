---
name: contributing-run-tests
description: Use before running tests or verification checks locally in xormania/symfony-dev.
---

# Run the checks a change needs

Follow [AGENTS.md](../../../AGENTS.md) and [CONTRIBUTING.md](../../../CONTRIBUTING.md).

## Procedure

1. Run core package checks for any PHP, config, doc, or tooling change:
   `python3 tools/validate-composer.py`, `composer run docs:check`, `composer test`, and
   `python3 -m unittest discover -s tests`.
2. For dependency or compatibility changes, also verify `--prefer-lowest --prefer-stable`.
3. For changes to `website/` or published Markdown guides, validate and test `website/` per
   [website/README.md](../../../website/README.md) (`--check-links` + website PHPUnit).
4. For changes to `dev/`, provider launchers, or consumer lifecycle behavior, run
   `SYMFONY_DEV_TEST_TMUX=1 python3 -m unittest discover -s dev/tests -p 'test_*.py'` (see
   [dev/AGENTS.md](../../../dev/AGENTS.md)).
5. After committing, run `python3 tools/check-package.py` (add `--consumer` for archive/plugin changes) and
   `python3 scripts/check_attribution.py --audit --head HEAD`.
6. Report every check as passed, failed, or not run (with reason).
