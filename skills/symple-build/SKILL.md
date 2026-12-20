---
name: symple-build
description: Use for zero-regex graph-first Symfony and PHP navigation, compiled DI/route/template/entity/config/doc traversal, structural PHP/Twig/YAML AST queries, Mago/Symfony diagnostics, and native Maker discovery while building features in a Symfony application.
---

# Navigate and analyze Symfony code (zero-regex, graph & AST first)

Follow the application's instructions and authorized task.

Symple's Serena session disables regex search/bulk-replace (`fs.search_for_pattern`, `edit.replace_in_files`)
by default (re-enableable via `extra.symple.allow-regex-search: true`). Navigate by semantic node ID
(`service:`, `symbol:`, `route:`, `template:`, `event:`, `command:`, `message:`, `attribute:`, `entity:`,
`permission:`, `form:`, `component:`, `config:`, `parameter:`), structural AST queries, and Markdown heading
ASTs instead of regex grep or line/character offsets.

## Procedure

1. Refresh compiled Symfony container and semantic graph facts with
   `vendor/bin/symple prepare --trust-project-code` after source, template, test, dependency, service
   configuration or environment changes (Markdown doc edits never invalidate PHP preparation).
2. Start from the semantic graph, AST query, and docs facades through Serena MCP (`symple-mago --trust-project-code serena`),
   the CLI, or Mate:
   - **Graph traversal & blast radius (with live doc impact)**: `s.symfony.node(query)`,
     `s.symfony.neighbors(query, direction, depth)`, `s.symfony.impact(query)` (incoming dependencies across
     DI, PHP, Twig, routes, events, commands, Messenger, Doctrine entities, forms, permissions, components,
     YAML config, and referencing Markdown doc sections), `s.symfony.search_nodes(query, kind)`, and
     `s.symfony.graph_summary()`; from CLI/Mate use `vendor/bin/symple graph ... --format=json` or `symple_graph`.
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
4. Apply formatting, native fixes, Serena symbolic edits, and `s.docs.replace_section` edits directly,
   inspect the diff, and re-run `symple prepare --trust-project-code` after structural PHP/Twig/YAML changes.
5. Hand off to `mate-symple-verify` when verifying live HTTP responses, profiles, or browser behavior.
