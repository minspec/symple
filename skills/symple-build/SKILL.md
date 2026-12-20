---
name: symple-build
description: Use for proactive whole-application intelligence, zero-regex 20-kind Symfony semantic graph traversal, AST-verified transactional cross-layer refactoring, structural PHP/Twig/YAML/Markdown AST queries, Mago/Symfony diagnostics, and native Maker discovery while building features in a Symfony application.
---

# Navigate, understand, and refactor Symfony code (intelligence, graph & AST first)

Follow the application's instructions and authorized task.

Symple's Serena session disables regex search/bulk-replace (`fs.search_for_pattern`, `edit.replace_in_files`)
by default (re-enableable via `extra.symple.allow-regex-search: true`). Start with whole-application
intelligence (`s.intel.*` / `symple intel` / `symple_intel`) and navigate by semantic node ID across all
20 kinds (`service:`, `symbol:`, `route:`, `template:`, `event:`, `command:`, `message:`, `attribute:`,
`entity:`, `permission:`, `form:`, `component:`, `config:`, `parameter:`, `translation:`, `stimulus:`,
`workflow:`, `firewall:`, `env_var:`, `test:`), structural AST queries, and Markdown heading ASTs instead
of regex grep or line/character offsets.

## Procedure

1. Refresh compiled Symfony container, 20-kind semantic graph, and evolution ledger facts with
   `vendor/bin/symple prepare --trust-project-code` after source, template, test, dependency, service
   configuration or environment changes (Markdown doc edits never invalidate PHP preparation).
2. Orient and plan through Serena MCP (`symple-mago --trust-project-code serena`), the CLI, or Mate:
   - **Proactive whole-application intelligence (`s.intel.*` / `symple intel` / `symple_intel`)**:
     - `s.intel.briefing()` — cold-start architectural map (detected ecosystem profile, bounded contexts,
       keystones, prioritized anomalies, runtime signals, and latest evolution delta).
     - `s.intel.anomalies(severity, category)` — 12 cross-plane unasked anomaly detectors (unprotected
       mutating routes, worker-mode stateful service mutations, unhandled messages, dead events, broken
       references, orphan surfaces, untested keystones, doc drift, dependency cycles, leaky architecture,
       CSP inline styles, undeclared env vars, plus custom `<state_dir>/mago/invariants.json` rules).
     - `s.intel.domains()`, `s.intel.trace(node_id)`, `s.intel.evolution()`, and `s.intel.invariants(check=True)`.
     - `s.intel.overlay(buffers)`, `s.intel.drift(buffers)`, and `s.intel.calibrate()` — compose multi-plane
       truth (`buffer | disk | compiled | runtime`) with explicit blind spots and shared budgets, surface
       live cross-plane divergence for unsaved edits without touching disk, and audit observer calibration.
     - `s.intel.simulate(targets)` — run BEFORE editing a node ID or file path to see impacted layers,
       exact `required_tests`, untested impacted nodes, security impact, affected docs, and dynamic warnings.
   - **Transactional cross-layer refactoring (`s.intel.rename_*` / `symple refactor` / `symple_refactor`)**:
     - `s.intel.rename_route(old, new, apply=False)`, `s.intel.rename_template(old, new, apply=False)`, and
       `s.intel.rename_parameter(old, new, apply=False)` plan and atomically apply AST-verified renames
       across PHP, Twig, YAML, and Markdown inline code spans (with syntax verification, dynamic-edge
       safety gating, and rollback).
   - **Graph traversal & blast radius (with live doc impact)**: `s.symfony.node(query)`,
     `s.symfony.neighbors(query, direction, depth)`, `s.symfony.impact(query)`,
     `s.symfony.search_nodes(query, kind)`, and `s.symfony.graph_summary()`; from CLI/Mate use
     `vendor/bin/symple graph ... --format=json` or `symple_graph`.
   - **Documentation (Markdown AST)**: `s.docs.list()`, `s.docs.outline(path)`, `s.docs.read_section(path, heading)`,
     `s.docs.search(query)`, `s.docs.check_links()`, `s.docs.references(node_id)`, `s.docs.replace_section(...)`,
     and `s.docs.insert_section(...)`; from CLI/Mate use `vendor/bin/symple docs ... --format=json` or `symple_docs`.
   - **Structural AST queries (PHP / Twig / YAML)**: `s.ast.php(...)` (`nikic/php-parser`), `s.ast.twig(...)`
     (`Twig\Node`), `s.ast.yaml(...)` and `s.ast.config_outline(...)` (`ruamel.yaml` / `Symfony\Component\Yaml`,
     skipping `config/secrets/` and `.env*`); from CLI/Mate use `vendor/bin/symple ast <php|twig|yaml> --format=json`
     or `symple_ast`.
   - **Compiled DI bindings**: `s.symfony.resolve_service(query)`, `vendor/bin/symple resolve-service QUERY --format=json`,
     or `symple_resolve_service` for alias chains, constructor dependencies, tags, and reverse consumers.
   - **Typed PHP graph & symbols**: `s.lsp.get_symbol_references(...)` for Mago's compiled PHP dependency
     graph and `s.lsp.find_symbol(...)` / `s.lsp.get_symbols_overview(...)` for AST-backed PHP structure.
   - **Full-stack diagnostics**: `s.lsp.get_diagnostics_for_file(path)` / `s.symfony.get_file_diagnostics(path)`
     for combined Mago + Symfony diagnostics across PHP, Twig, YAML, and XML; `s.symfony.diagnose_project(paths)`
     or `vendor/bin/symple-mago --trust-project-code symfony-check --format=json` for project-wide Symfony checks;
     native `vendor/bin/mago` or `vendor/bin/symple-mago --trust-project-code check|lint|analyze` for PHP.
3. Discover installed Maker options with `symple_tools` (`kind=maker`, `trustProjectCode=true`) before
   generating boilerplate.
4. Apply formatting, native fixes, transactional cross-layer refactors, Serena symbolic edits, and
   `s.docs.replace_section` edits directly, inspect the diff, run the `required_tests` returned by
   `simulate`, and re-run `symple prepare --trust-project-code` to record the evolution delta.
5. Hand off to `mate-symple-verify` when verifying live HTTP responses, profiles, or browser behavior.
