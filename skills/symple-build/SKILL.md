---
name: symple-build
description: Use for graph-first Symfony and PHP navigation, compiled DI/route/template/event/command/message traversal, Mago/Symfony diagnostics, and native Maker discovery while building features in a Symfony application.
---

# Navigate and analyze Symfony code (graph-first)

Follow the application's instructions and authorized task.

Prefer traversing the compiled Symfony semantic graph and AST-backed PHP symbols over regex text searches,
grep chains, or counting line/character offsets. Query entities by semantic ID (`service:`, `symbol:`,
`route:`, `template:`, `event:`, `command:`, `message:`) and walk typed edges before opening raw files.

## Procedure

1. Refresh compiled Symfony container and semantic graph facts with
   `vendor/bin/symple prepare --trust-project-code` after source, template, test, dependency, service
   configuration or environment changes.
2. Start from the semantic graph through Serena MCP (`symple-mago --trust-project-code serena`), the CLI,
   or Mate rather than scraping source text:
   - **Graph traversal & blast radius**: `s.symfony.node(query)`, `s.symfony.neighbors(query, direction, depth)`,
     `s.symfony.impact(query)` (incoming dependencies/callers across DI, PHP, Twig, routes, events, commands,
     and Messenger), `s.symfony.search_nodes(query, kind)`, and `s.symfony.graph_summary()`; from CLI/Mate
     use `vendor/bin/symple graph <summary|search|node|neighbors|impact> [QUERY] --format=json` or
     `symple_graph`.
   - **Compiled DI bindings**: `s.symfony.resolve_service(query)`, `vendor/bin/symple resolve-service QUERY --format=json`,
     or `symple_resolve_service` for alias chains, constructor dependencies, tags, and reverse consumers.
   - **Typed PHP graph & AST structure**: `s.lsp.get_symbol_references(...)` for Mago's compiled PHP dependency
     graph and `s.lsp.find_symbol(...)` / `s.lsp.get_symbols_overview(...)` for AST-backed PHP structure.
   - **Full-stack diagnostics**: `s.lsp.get_diagnostics_for_file(path)` / `s.symfony.get_file_diagnostics(path)`
     for combined Mago + Symfony diagnostics across PHP, Twig, YAML, and XML; `s.symfony.diagnose_project(paths)`
     or `vendor/bin/symple-mago --trust-project-code symfony-check --format=json` for project-wide Symfony checks;
     native `vendor/bin/mago` or `vendor/bin/symple-mago --trust-project-code check|lint|analyze` for PHP.
3. Discover installed Maker options with `symple_tools` (`kind=maker`, `trustProjectCode=true`) before
   generating boilerplate.
4. Apply formatting, native fixes and Serena edits directly with `symple-mago --trust-project-code`,
   inspect the diff, and re-run `symple prepare --trust-project-code` after structural changes.
5. Hand off to `mate-symple-verify` when verifying live HTTP responses, profiles, or browser behavior.
