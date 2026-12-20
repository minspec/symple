# Testing and Configuration Graph Guide

Symple organizes its development configuration, behavioral contracts, test ports/adapters,
fault-witness calibration, and obligation discovery as a hexagonal, graph-backed system under
`dev/conf/`.

> **Shipped-archive boundary:** Every file under `dev/conf/` is excluded from exported Composer
> archives via `.gitattributes` (`/dev export-ignore`) and verified by `tools/check-package.py`.
> Consumer runtime configuration remains in `composer.json` (`extra.symple`).

## Configuration Graph (`dev/conf/`)

All non-shipped repository configuration lives in YAML under `dev/conf/<category>/*.yml` and is
indexed by `dev/conf/index.yml` as a directed acyclic graph of nodes and edges (`depends_on`,
`consumed_by`, `enforced_by`, `gated_by`).

| Node ID | File | Purpose |
| --- | --- | --- |
| `conf.ci.lanes` | `dev/conf/ci/lanes.yml` | Fail-closed CI lane rules, governance docs allowlist, provider workflow paths, and selection examples |
| `conf.deps.pins` | `dev/conf/deps/pins.yml` | Single inventory of exact Composer/npm pins, Docker image digests, provider tags, CI tool hashes, and GitHub Action SHAs (`tools/sync-deps.py`) |
| `conf.packaging.archive` | `dev/conf/packaging/archive.yml` | Shipped Composer archive allowlist/denylist, native provider allowlist, Mate tools, and consumer fixture defaults |
| `conf.harness.runtime` | `dev/conf/harness/runtime.yml` | Dev harness paths, loopback/port bounds, timeouts, tmux lifecycle stages, and Serena identity |
| `conf.contracts.resolution` | `dev/conf/contracts/resolution.yml` | Authoritative 20-kind priority order, discriminating collision scenarios, surface ambiguity promises, and docs target expansion |
| `conf.contracts.stale_binding` | `dev/conf/contracts/stale_binding.yml` | Prepare-edit-refuse-refresh lifecycle scenario and controlled replay outcomes |
| `conf.contracts.multi_plane` | `dev/conf/contracts/multi_plane.yml` | Structured multi-plane overlay drift findings and HTTP method-sensitive route attribution rules |
| `conf.contracts.calibration` | `dev/conf/contracts/calibration.yml` | Production observer calibration rules and test-kit fault-witness catalog |
| `conf.tests.obligations` | `dev/conf/tests/obligations.yml` | Independent obligation map linking guarantees to contracts, adapters, discoverable PHP/Python tests, and CI lanes |

Both Python (`dev/conf_graph.py`) and PHP (`tests/Support/ConfigGraph.php`) load this graph
using real YAML parsers (zero regex):

```bash
python3 dev/conf_graph.py --validate
python3 dev/conf_graph.py --list
python3 dev/conf_graph.py --ref conf.ci.lanes#classification_examples
```

## Hexagonal Test Architecture

1. **Independent behavioral contracts (`dev/conf/contracts/*.yml`, `dev/testkit/contracts.py`,
   `tests/Support/TestKit/*Evaluator.php`)** state expected outcomes independently of the
   production resolvers and observers they judge.
2. **Test ports (`dev/testkit/ports.py`, `tests/Support/TestKit/SurfaceAdapter.php`)** describe
   what a scenario needs to observe (`BindingLookupPort`, `WorkspaceControlPort`, `SurfaceAdapter`)
   without coupling scenarios to Docker, MCP, tmux, or CLI formatting.
3. **Adapters (`dev/testkit/adapters.py`, `tests/Support/TestKit/CliSurfaceAdapter.php`,
   `MateSurfaceAdapter.php`)** run the same contract against controlled replay peers, direct PHP
   and Python domain APIs, CLI, Mate, and live Serena REPL sessions.
4. **Test-kit fault-witness calibration (`dev/testkit/calibration.py`,
   `tests/Support/TestKit/FaultWitnessRunner.php`)** classifies isolated planted defects into
   `caught_fault`, `escaped_fault`, `unrelated_failure`, `invalid_control`, or `setup_error`
   (distinct from Symple's product `CalibrationHarness`, which evaluates application observers).
5. **Independent obligation discovery (`dev/tests/test_obligations.py`,
   `tests/Contract/ObligationCoverageTest.php`)** verifies every guarantee in
   `dev/conf/tests/obligations.yml` resolves to live, discoverable PHP/Python test methods and
   valid CI lanes.
6. **AST architecture & zero-regex guards (`dev/tests/test_architecture_boundaries.py`,
   `tests/Contract/ObligationCoverageTest.php`)** verify independent contract modules never import
   production resolvers and keep `tests/`, `dev/`, and `tools/` free of regular expressions.

## Contributor Walkthrough

Follow this 4-step workflow to exercise, calibrate, or extend a guarantee:

### 1. Discover an obligation and its owning contract

```bash
python3 dev/conf_graph.py --ref conf.tests.obligations#obligations
```

Pick a guarantee — for example, `stale_binding_lifecycle`, owned by
`dev/conf/contracts/stale_binding.yml`.

### 2. Run the focused contract across adapters

```bash
python3 -m unittest dev/tests/test_fault_witnesses.py
python3 -m unittest dev/tests/test_check_mago.py
vendor/bin/phpunit tests/Contract/ResolutionParityContractTest.php
vendor/bin/phpunit tests/Contract/TestKitCalibrationTest.php
```

`test_stale_binding_experience_across_controlled_and_real_adapters` drives the exact same
`evaluate_stale_binding_experience` contract through `ControlledReplayBindingAdapter`,
`PythonDomainBindingAdapter` (`symple_php_domain` + `verify-preparation.php`), and
`PhpCliBindingAdapter` (`bin/symple resolve-service`).

### 3. Verify sensitivity with a controlled fault witness

Add or inspect a fault witness in `dev/conf/contracts/calibration.yml` and run:

```bash
python3 -m unittest dev/tests/test_fault_witnesses.py -v
vendor/bin/phpunit tests/Contract/TestKitCalibrationTest.php
```

A healthy control must pass, unaffected controls must stay green, and the planted defect must
classify as `caught_fault` with the exact expected `violation_code` (for example,
`STALE_SUCCESS_RETURNED` when an obsolete binding returns `found=true` with an old
`preparation_generation`).

### 4. Extend to a new variant or adapter

- **New collision variant:** add one entry under `discriminating_collisions` in
  `dev/conf/contracts/resolution.yml` — PHPUnit (`SymfonyGraph`, `ApplicationIntelligence::trace`,
  CLI, Mate) and Python (`symple_php_domain.graph`) pick it up automatically.
- **New binding adapter:** implement `BindingLookupPort` (`name` + `resolve_binding`) in
  `dev/testkit/adapters.py` and pass it to `evaluate_stale_binding_experience` without editing
  contract expectations.

## CI Lane Selection and Live Consumer Observation

Inspect exact lane selection and reasons for any set of changed paths:

```bash
python3 tools/ci-changes.py --event pull_request --paths src/Engine/PatchTransaction.php
python3 tools/ci-changes.py --event pull_request --paths resources/mago/Dockerfile dev/check-mago.py
python3 tools/ci-changes.py --event pull_request --paths AGENTS.md docs/repository-gates.md
```

In GitHub Actions, the `archive-consumer` job boots the single tmux lifecycle session and runs
`python3 dev/tests/test_live_consumer.py --observe "$run_dir"` directly against it — streaming
live output, correlating an active operation with the final timeline, and distinguishing a
consumer failure (non-zero exit code) from a missing live observation (`LIVE_OBSERVATION_MISSING`).
