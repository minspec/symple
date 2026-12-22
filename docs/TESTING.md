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
| `python3 tools/verify.py calibrate` | Measure planted defects and harmless controls against the root PHPUnit and repository Python suites |
| `python3 tools/verify.py antt` | Run paired calibration, check observed recovery and verdicts, and replay accepted proofs with both AnTT kernels |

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
- **`dev/testkit/calibrate.py`** uses an isolated copy with its own Composer autoload map. Each fault names a test and an assertion. Credit requires a clean baseline, a unique changed target, the same executed tests and a matching assertion failure. Missing evidence, execution errors, changed populations and failures with no matching witness are inconclusive and fail the run. Additional failures are recorded separately from credited witnesses. Negative controls must pass.

## Checking the tests with AnTT

The experiment asks two questions. Can a recovery routine write and restore a file without an endpoint check noticing? Can an unrelated failure get credit for catching a fault?

The ordinary fast suite still runs without Rust. Full CI runs the experiment in the existing verification job. The dependency is confined to development. [AnTT](https://github.com/anthropics/rattle/tree/3237c1496bb7566637d2bacf51c67d8c984d4e56/antt) is a research preview. Use Linux, the root Composer install, Python, Git, rustup and a C compiler. From the repository root, build the pinned checkers once in a new directory.

```bash
rev=$(python3 -c 'from dev.conf_graph import load_config_graph; print(load_config_graph().data("conf.deps.pins")["tool_versions"]["antt"]["revision"])')
work=$(mktemp -d)
git -C "$work" init
git -C "$work" sparse-checkout init --no-cone
git -C "$work" sparse-checkout set --no-cone '/antt/' '!/antt/mathlib/'
git -C "$work" remote add origin https://github.com/anthropics/rattle.git
git -C "$work" fetch --depth=1 --filter=blob:none origin "$rev"
git -C "$work" checkout --detach FETCH_HEAD
(cd "$work/antt" && CARGO_PROFILE_DEV_OVERFLOW_CHECKS=true CARGO_INCREMENTAL=0 cargo build --locked -p antt -p antt-core)
export PATH="$work/antt/target/debug:$PATH"
python3 tools/verify.py antt
```

To collect only the empirical evidence, run `python3 tools/verify.py calibrate --compare-recovery --json-out out/calibration.json`. To iterate on the model alone, run `antt check --no-cache dev/antt/src`.

### Reading a run

Each invocation creates a new directory under `out/antt/`. CI retains it as `antt-evidence` for 14 days. A failed run can have partial evidence.

- `calibration.json` records test populations, timing, observed failures, credited witnesses, mutation hashes and the three recovery matrices. `comparison` pairs the same M15 mutation with and without the new recovery method. Each arm must pass its own clean baseline. The older arm can pass M15 or catch it at its registered witness. Any other failure requires inspection.
- `green/src/Observed.antt` contains closed equations. `trial_00` scores the comparison arm. The remaining trials follow the order of `results` in the JSON. For each, AnTT checks the reported verdict and the required result independently. The 32 `decision` cases compare the Python and AnTT classifiers over their entire input domain.
- `RecoveryTraceTest` varies the second write and both move endpoints independently, with one applied companion write. The resulting 27 cases include 19 conflicts, seven rollbacks and one journal cleanup. The recorder observes the real filesystem adapter. `Recovery.antt` predicts the receipt, disk state and ordered mutation calls, including the content of writes. The positive equations cover the clean run, harmless control and eight unaffected M15 cases.
- `endpoint` checks all 27 M15 observations with only the operation histories hidden. In `red/src/Observed.antt`, the complete observations for the same 19 conflicts must each fail by type mismatch. A twentieth claim tries to credit a runner error. Every signature must be admitted and every body rejected for the expected reason. A syntax error or crash fails the experiment.
- `result.json` records the tested Git revision, checker hashes, expected upstream revision, versions, elapsed time and verdicts. Inspect `green/checker.json`, `green/kernels.txt` and `red/checker.json` for the underlying evidence. CI pins the source and caches only the executables. Local runs use the binaries on PATH. Each check has a fresh proof cache and the accepted project is replayed with `antt-core --kernel both`.

### Limits and extension

The proofs cover the verdict rules and finite observations. The fixture, recorder, runner and conversion of their output to closed terms remain trusted. The experiment cannot observe operations outside the decorated store, arbitrary crashes, all journal configurations or all possible software defects. A test with no matching seeded fault has unknown sensitivity. The development and website suites run separately in fast verification.

To add a fault, register its unique before/after edit and specific witness in `dev/testkit/calibrate.py`. Check that the unchanged test runs, that the planted defect reaches the intended assertion and that reverting it restores the baseline. Keep application-specific predictions in `dev/antt/src/`. Encode observations with the closed vocabulary in `dev/testkit/obligations.py` and add a deliberately false claim for the new property.
