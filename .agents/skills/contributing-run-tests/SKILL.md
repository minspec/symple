---
name: contributing-run-tests
description: Use before running tests or verification checks locally in minspec/symple.
---

# Run the checks a change needs

Follow [AGENTS.md](../../../AGENTS.md), [CONTRIBUTING.md](../../../CONTRIBUTING.md), and [docs/TESTING.md](../../../docs/TESTING.md).

## Procedure

1. Run the unified fast suite for any PHP, Python, config, doc, or CI change:
   `python3 tools/verify.py fast` (runs PHP/Python/Bash syntax, Composer validation, `docs:check`,
   config graph, `bloat-check`, archive containment, attribution audit, root & website PHPUnit,
   Python suites, and ShellCheck/actionlint when available).
2. For dependency or compatibility changes, also run `python3 tools/verify.py lowest --isolated`.
3. For changes to `website/` or published Markdown guides, also build the static site with
   `php website/bin/build --output=/tmp/site --base-path=/symple --branch=main --check-links`.
4. After committing, re-run `python3 tools/verify.py fast` (which inspects committed `HEAD` via
   `tools/check-package.py` and `scripts/check_attribution.py`). For archive, plugin, or consumer
   lifecycle changes, run `python3 tools/verify.py consumer` (optionally `--scenario core` or `--tmux`).
5. For major test-suite changes, run `python3 tools/verify.py calibrate` to confirm planted defects
   are caught with zero false positives.
6. Report every check as passed, failed, or not run (with reason).
