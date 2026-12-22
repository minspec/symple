# Testing, Verification, and Configuration Graph Guide

Symple uses one unified verification CLI (`tools/verify.py`), a 6-node YAML configuration graph
(`dev/conf/`), a lean hexagonal PHP test kit (`tests/Support/`), and automated AST-based
inventory, bloat detection, and planted-defect calibration (`dev/testkit/`).

> **Shipped-archive boundary:** Everything under `dev/`, `tests/`, `tools/`, and `docs/` is
> excluded from exported Composer archives via `.gitattributes` and verified by
> `tools/check-package.py`. Consumer runtime configuration lives exclusively in `composer.json`
> (`extra.symple`).

## Unified Verification CLI (`tools/verify.py`)

CI workflows and local contributors invoke the exact same commands:

| Command | Purpose |
| --- | --- |
| `python3 tools/verify.py fast` | Fast fail-fast suite: PHP lint, Python `py_compile` (all tracked `.py` files), Bash syntax, Composer validation, `docs:check`, config-graph validation, dependency pin checks, `bloat-check`, archive containment, attribution audit, PHPUnit, website PHPUnit, Python suites, and ShellCheck/actionlint when installed (`--strict-tools` requires all optional linters) |
| `python3 tools/verify.py lowest --isolated` | Verify PHPUnit against `--prefer-lowest` dependencies in a disposable temp copy (leaves local `composer.lock` untouched) |
| `python3 tools/verify.py audit` | Audit all Composer lockfiles (`composer.lock`, `dev/app/composer.lock`, `website/composer.lock`) and Serena `uv.lock` |
| `python3 tools/verify.py consumer [--scenario NAME] [--tmux]` | Run all exported archive scenarios or select `core`, `fresh`, `paths`, or `flex`. The core scenario verifies Mate 1.x installation, updates, application-owned instructions and skill overrides, and detach. Use `--tmux` locally for an attachable session with live JSONL telemetry. |
| `python3 tools/verify.py providers` | Run Docker Mago CLI + Serena composite LSP checks on a single clean installed consumer |
| `python3 tools/verify.py browser [--docker] [dev/app]` | Run headless Chromium diagnostics capture against a prepared consumer |
| `python3 tools/verify.py select --event pull_request --paths ...` | Inspect fail-closed CI lane selection |
| `python3 tools/verify.py inventory [--markdown]` | Generate automated AST + CI workflow inventory (JSON or Markdown) |
| `python3 tools/verify.py bloat-check` | Enforce zero-regex AST guards, file/assertion budgets, fixture discipline, and CI workflow slot limits |
| `python3 tools/verify.py calibrate` | Run real planted-defect mutations and negative controls against the live PHP/Python suites |

## Configuration Graph (`dev/conf/`)

Non-shipped development configuration lives under `dev/conf/<category>/*.yml` and is indexed as a
validated DAG in `dev/conf/index.yml` (loaded via zero-regex YAML parsers in `dev/conf_graph.py`
and `tests/Support/ConfigGraph.php`):

| Node ID | File | Purpose |
| --- | --- | --- |
| `conf.ci.lanes` | `dev/conf/ci/lanes.yml` | Fail-closed CI lane rules, governance docs allowlist, provider workflow paths, and arm64 recipe paths |
| `conf.deps.pins` | `dev/conf/deps/pins.yml` | Single inventory of exact Composer/npm pins, Docker image digests, provider tags, CI tool hashes, and GitHub Action SHAs (`tools/sync-deps.py`) |
| `conf.packaging.archive` | `dev/conf/packaging/archive.yml` | Shipped Composer archive allowlist/denylist, public Mate tool catalog, and consumer fixture defaults |
| `conf.harness.runtime` | `dev/conf/harness/runtime.yml` | Development harness paths, loopback port bounds, timeouts, and optional tmux settings |
| `conf.contracts.resolution` | `dev/conf/contracts/resolution.yml` | Authoritative 20-kind resolution priority order, discriminating collisions, and 20-kind docs expansion fixtures |
| `conf.tests.policy` | `dev/conf/tests/policy.yml` | Automated zero-regex AST rules, independent support boundaries, and ongoing test/CI bloat budgets |

Update provider version pins in `dev/conf/deps/pins.yml`. Run `python3 tools/sync-deps.py --apply`
to synchronize the manifests and build files, then refresh the affected lockfiles. The fast suite
runs `python3 tools/sync-deps.py --check` to detect drift.

## Hexagonal Test Architecture

### PHP TestKit (`tests/Support/`)

Every reusable PHP test capability has one single responsibility:

- **`TempWorkspace`** — isolated temp workspace creation, file/JSON writers, SHA-256 snapshotting, and recursive cleanup (zero `symfony/filesystem` test dependency).
- **`PreparedWorkspaceFixture`** — shared builder for prepared, unprepared, stale, corrupt, browser-diagnostics, and multi-plane order-overlay workspaces.
- **`SurfaceDriver`** — drives the same scenario uniformly through `Operations`, Symfony Console CLI, and Mate (`Capabilities`), asserting identical decoded envelopes.
- **`FakeSources`** — reusable parameterized `FactSource` and `Observer` stubs replacing per-test anonymous classes.
- **`FaultInjectingFileStore`** — deterministic path/occurrence fault injection for `PatchTransaction` commit, rollback, and crash-recovery verification.
- **`ConfigGraph`** — zero-regex YAML config-graph reader shared with Python.

### Ongoing Bloat Prevention and Calibration (`dev/testkit/`)

- **`dev/testkit/inventory.py`** uses `nikic/php-parser` (PHP AST), Python `ast`, and `dev/conf_graph.py` (YAML) to produce a reproducible inventory of test LOC, methods, static assertions, and CI runner boots.
- **`dev/testkit/bloat.py`** runs on every CI build via `tools/verify.py fast`, failing if any PR introduces:
  - regex (`re` / `preg_*`) in `tests/`, `dev/`, `tools/`, or semantic `src/` engines;
  - production analyzer imports in independent support modules;
  - hand-written `manifest.json` fixtures outside `PreparedWorkspaceFixture` / `PreparationSnapshotTest`;
  - oversized test files or combinatorial assertion explosions;
  - workflow count / runner-slot bloat or `mago-providers.yml` trigger drift from `dev/conf/ci/lanes.yml`;
  - redundant dev dependencies (such as `symfony/filesystem`).
- **`dev/testkit/calibrate.py`** copies a checkout into an isolated workspace (with its own PSR-4 autoload map so PHP always loads the mutated workspace's `src/`), verifies the unmutated baseline passes first, and injects real production defects plus harmless negative controls to prove tests catch genuine regressions without false positives.
