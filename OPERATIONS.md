# Operations Reference (`minspec/symple`)

For installation and `extra.symple` configuration examples, see [README.md](README.md). Use this reference to run a specific integration yourself or inspect what the package does in your application.

| Task | Instructions |
| --- | --- |
| Connect an MCP client or use a separate Docker host | [Set up and inspect the development environment](#set-up-and-inspect-the-development-environment) and [Prepare the providers on the Docker host](#prepare-the-providers-on-the-docker-host). |
| Inspect PHP, Twig or compiled Symfony wiring | [Inspect and change source](#inspect-and-change-source) · [Prepare compiled Symfony facts](#prepare-compiled-symfony-facts) |
| Verify a feature or diagnose a failed request | [Diagnose a request](#diagnose-a-request) · [Browser diagnostics](#browser-diagnostics) |
| Discover native Maker or Mate definitions | [Native capability metadata](#native-capability-metadata) |
| Remove the development package or reconnect later | [Detach before removing symple](#detach-before-removing-symple) |

Run Composer, Symfony, Mate, native Mago and `symple prepare` in the application's PHP runtime.
For a containerized application, run the Docker provider launcher and browser from the host checkout.
Use the [split checks](#split-the-checks-between-the-host-and-application-php) to diagnose either side.

The standalone CLI defaults project operations to the current directory. It requires a real `composer.json` and never searches parent directories. Select the intended application explicitly with `--project-root` when working across applications or worktrees. Mate binds the same operations to its `%mate.root_dir%`.

## Set up and inspect the development environment

**Before installing or upgrading**, run `composer config --json extra.symple.auto-setup false` in the
application if you want to handle setup and Mate discovery yourself. Do this before following the
[installation guide](README.md#install), especially if the checkout has separate host and container paths
or you need to [preserve root instructions](https://minspec.github.io/symple/onboarding/#discover-mate-tools-without-changing-root-instructions).

The default development install configures missing Symple files, initializes Mate if needed and runs
discovery. Check the changes to Composer metadata, skills, `AGENTS.md` and `CLAUDE.md`. With automatic
setup, you can call `vendor/bin/mate tools:call symple_project --format=json` immediately.

Symple starts Mate with a separate class loader during automatic setup and discovery. This skips
the application's and unrelated packages' `autoload.files` entries. Mate still loads its own project
configuration and enabled extensions. Other Composer plugins and application scripts run independently.

Inspect the checkout from the project root in application PHP.

```sh
vendor/bin/symple inspect --format=json
vendor/bin/symple environment --format=json
```

For manual setup, preview `vendor/bin/symple setup --format=json`. In a native checkout, repeat it
with `--apply` after reviewing the files. For Symfony Docker use the host path example below.
In a trusted project, `vendor/bin/symple environment --probe --trust-project-code --format=json`
adds execution checks.

Setting `extra.symple.auto-setup` to `false` stops Symple's automatic setup and discovery on future
installs and updates. It preserves existing files. Use [detach](#detach-before-removing-symple)
to remove managed integrations. Composer, Flex and other plugins can still change files.
Run `composer config --json extra.symple.auto-setup true` to restore automatic setup.

`minspec/symple` requires Symfony's debug pack and the Monolog Mate extension as part of its Composer installation. Symfony Flex can replace the debug pack and its nested profiler pack with direct component requirements. Setup and environment inspection report the installed components even when neither pack name appears in the lock. If a fork or the application itself provides or replaces a component, the report identifies which package satisfies Composer's constraint.

When Flex first applies a recipe for a development-only dependency during an `auto-setup: true` install, `symple` preserves existing application files and scopes newly added bundle registrations to `dev` and `test`, keeping cold `--no-dev` production deployments bootable.

`environment` reports per-module readiness and preparation state. `--probe` adds native execution checks and requires `--trust-project-code`. Probes also run Docker-backed version checks for Mago and Serena, which can acquire provider images on first use.

`--client=none|claude|codex|custom` selects an optional Serena MCP registration. Use `--server-name` to override `extra.symple.server-name` and `--mcp-file` / `--mcp-format` for custom client files without colliding with sibling MCP servers.

For **Symfony Docker**, use the following setup preview from the host checkout. Supply both the application
path inside the PHP service and the checkout path visible to the host. Choose the client before the first
setup and repeat the command with `--apply` after reviewing the plan.

```sh
docker compose exec -T php vendor/bin/symple setup --project-root=/app --host-project-root="$PWD" \
    --client=codex --format=json
```

`--host-project-root` affects only generated MCP paths and client working-directory settings. Setup validates its path form but does not verify that host path from the container; `mcp_binding.verified` remains `false`.

The separate `--save-project-trust` option inserts the launcher's `--trust-project-code` flag into newly generated Serena bindings. Saving it authorizes both code execution and direct source edits over the writable `/app` mount at the selected path on every future connection, including later checkouts, with no commit binding or expiry. New bindings without saved permission refuse to start until authorized. Existing bindings are preserved: adding `--save-project-trust` later does not update them, and omitting it does not revoke earlier permission. To revoke recurring permission, remove `--trust-project-code` from saved arguments and stop any already running Serena provider.

The corresponding Mate tools are `symple_project`, `symple_setup`, `symple_detach`, `symple_environment`, `symple_prepare`, `symple_graph`, `symple_resolve_service`, `symple_tools`, and `symple_browser_diagnostics`.

### Split the checks between the host and application PHP

Use `--runtime=native` (the default) when the same environment runs application PHP and the
provider launchers. If only the host can run Docker and only the PHP container can boot Mate,
run this from a **trusted checkout on the host** with the application's Compose service running.

```sh
vendor/bin/symple environment --runtime=symfony-docker --probe --trust-project-code --format=json
```

The command uses the host's Compose project and context, the service's configured user and the
same Composer binary directory in both mounts. Override the defaults with `--compose-service=php`
and `--application-root=/app`. Check that both roots refer to this checkout. Host PHP must be able
to start Symple. If Composer's platform check prevents that, use a compatible host installation
of Symple with `--project-root="$PWD"`. Keep the Docker socket on the host.

- `data.runtimes.host` checks the local project binding, provider versions and browser launcher.
  It reports the project's Playwright Test manifest separately. A missing manifest is normal when
  using only the standalone browser. `https_port` comes from `docker compose port` for port 443
  and is null when unavailable. A version or help command cannot verify a live session or page.
- `data.runtimes.application` reports the Compose invocation, PHP version, installed dependencies,
  Maker and Mate discovery, enabled debug and profiler checks, and Symfony wiring freshness.
  Run Composer, Mate, Symfony console and `symple prepare` in this runtime.
  If Compose is asked to run PHP but no valid report comes back, Symple conservatively sets
  `project_code_executed` to `true`. Project code may already have run during startup. A missing
  Docker executable or stopped service leaves the application flag `false`.
- Without `--probe`, the combined command inspects host files and previews the application invocation.
  No Compose command runs. With probes, exit 2 preserves evidence from the working side when
  the other side is incomplete. Inspect each failed probe's `reason` and `summary` and retry
  its recorded command in that runtime. Configuration and preparation findings remain separate
  from entry point results.

To retry either side independently, use the following from the host. Each returns its own
`data.probes`. Mate's `symple_environment` accepts `runtime`, `composeService` and `applicationRoot`
alongside `probe` and `trustProjectCode`. Select `application` for Mate running in a PHP container.

```sh
vendor/bin/symple environment --runtime=host --probe --trust-project-code --format=json
docker compose exec -T php vendor/bin/symple environment --runtime=application --probe --trust-project-code --format=json
```

For `image_unavailable`, [prewarm the providers](#prepare-the-providers-on-the-docker-host)
on the host and retry. Split probes check the local image first. For `service_unavailable`,
check `docker compose ps`. For `php_version_mismatch`, compare the reported versions with
`mate.php_version` in `mate/config.php` and run discovery with the project's PHP interpreter.
If the local binding is missing or differs, preview setup with the original client, server name
and host path before making changes.

### Custom Composer directories

With a project-local custom `vendor-dir`, invoke `symple mate` in Composer's configured binary directory.
Mate 1.0 Beta1 resolves extension files under `<application>/vendor`. During automatic setup, Symple
creates a relative `vendor` compatibility link if the path is unused. It preserves any existing
directory, file or foreign symlink.

With `auto-setup: false`, standalone `<bin-dir>/symple` commands work without this link. For manual Mate
setup, first ensure that `vendor` points to the configured `vendor-dir`, then run `<bin-dir>/symple mate init`
and `<bin-dir>/symple mate discover --composer`. Detach and plugin removal only remove a link that
Symple can identify as its own.

## Prepare the providers on the Docker host

Composer installs `vendor/bin/mago` for native CLI use in the application. The `vendor/bin/symple-mago` launcher uses Docker for isolated CLI checks and the Serena language server.

```sh
vendor/bin/symple-mago pull
vendor/bin/symple-mago version
vendor/bin/symple-mago version serena
```

The CLI provider uses the official digest-pinned Mago 1.68.0 binary in PHP 8.6.1. The Serena provider builds language-server and extension support from Mago 1.68.0 and pins upstream Serena at `d7cb7a7b`. Both recipes and Serena's dependency lock ship in the package. `SYMPLE_MAGO_IMAGE` selects a compatible custom image for both providers. See [the Serena Dockerfile](resources/mago/serena/Dockerfile).

### Verify a PHP method in the project provider

`symple-mago version serena` is a quick check of the binary in the image. To check a real lookup,
review and apply setup first. Then [prepare the Symfony wiring](#prepare-compiled-symfony-facts)
in the application's PHP runtime. Choose a Git-tracked PHP file and a method declared in it.
For example, run this on the Docker host from the checkout root, replacing both arguments with
your own controller and method.

```sh
vendor/bin/symple-mago --trust-project-code verify src/Controller/DevelopmentController.php DevelopmentController/health
```

The host needs Git and Docker. The provider image supplies the MCP client. Verification uses
an isolated checkout mount and temporary provider state. It inspects Symple's project binding without
running saved commands, changing client configuration or saving trust. A first run can build the image.

After host checks, the provider returns JSON. Exit 0 requires `checks.symbol` to be `resolved`
and all prior checks to pass. Incomplete verification exits 2. Invalid arguments, missing files
and Docker startup failures can stop the launcher before it produces JSON.

| Check | What to do if it fails |
| --- | --- |
| `installation`, `configuration`, `binding` | Check the image, Mago config and generated `mcp.json`. After moving a checkout, review the host command and `--project-root` in both the project and client bindings. Setup preserves existing files. |
| `symfony_wiring` | Run `symple prepare --trust-project-code` in application PHP after source, service or dependency edits, then repeat the exact lookup. |
| `analyzer` | Check the active extension hosts and worker startup. Serena reads the workspace `mago.toml`. If you use `--config`, make sure the workspace configuration also loads the prepared wiring. |
| `launcher`, `language_server` | Check MCP startup and whether Mago can return a symbol overview for the selected file. Check source paths and exclusions. |
| `symbol` | `missing` means the server returned an empty lookup after the file overview worked. Confirm the exact `Class/method` in that file. `not_run` means an earlier check stopped verification. |

A successful check proves a fresh provider session works. When adding or correcting a client binding,
reload the client's server list or start a fresh client session if the project server is missing.
An existing connection that resolves the same method can keep running.

## Inspect and change source

Use `vendor/bin/symple ast php --kind=attribute --attribute=Override` to find overrides on
methods, properties and class constants. Route and template analysis tracks arguments bound
in partial applications. A placeholder keeps its position during a rename.

Use `vendor/bin/symple ast twig --kind=variable` to find context variables. Template
analysis follows nested embeds and Twig 4 calls such as `include_only()` and
`render_sandboxed()`. When renaming a template, review warnings for computed names.

Use `vendor/bin/symple ast yaml --value=2026-12` to find unquoted dates by their spelling in
the file. With Symfony shell completion installed, the shell suggests directories for
`--project-root` and files or directories for `--path`.

`vendor/bin/symple-mago` mounts the checkout writable for formatting, fixing, analysis and Serena editing. Application commands require `--trust-project-code`. Pass `--config FILE` (or set `SYMPLE_MAGO_CONFIG`) when using a non-default Mago configuration path.

```sh
vendor/bin/symple-mago --trust-project-code check
vendor/bin/symple-mago --trust-project-code extension list --json
vendor/bin/symple-mago --trust-project-code extension validate
vendor/bin/symple-mago --trust-project-code symfony-check --format=json
vendor/bin/symple-mago --trust-project-code analyze --reporting-format json
vendor/bin/symple-mago --trust-project-code lint --reporting-format json src/
vendor/bin/symple-mago --trust-project-code twig:lint templates/
vendor/bin/symple-mago --trust-project-code format src/
vendor/bin/symple-mago --trust-project-code fix src/
vendor/bin/symple-mago --trust-project-code twig:fmt templates/
vendor/bin/symple-mago --trust-project-code serena
```

After preparation, check `analyzer-plugins` in the extension list. The `byte-kitsune/symfony-wiring`
plugin should report `"enabled": true`. Run `extension validate` to diagnose a worker startup failure.

Inside a Serena REPL session, `s.lsp.*` exposes Mago PHP AST/symbol navigation, edits, combined file diagnostics (`s.lsp.get_diagnostics_for_file`), and freshness-gated PHP dependency graph edges (`s.lsp.get_symbol_references`). `s.symfony.*` exposes graph-first Symfony navigation (`graph_summary`, `search_nodes`, `node`, `neighbors`, `impact`, `resolve_service`) over compiled services, symbols, routes, templates, events, commands, and messages, plus completeness-preserving diagnostics (`get_file_diagnostics`, `diagnose_project`) across PHP, Twig, YAML, and XML.

## Prepare compiled Symfony facts

Run preparation from the project root in application PHP. In Symfony Docker, prefix the command
with `docker compose exec -T php`. Repeat it after source, test, configuration or dependency changes.

```sh
vendor/bin/symple prepare --trust-project-code --format=json
vendor/bin/symple resolve-service 'App\Service\ExampleInterface' --format=json
vendor/bin/symple graph impact 'route:app_home' --format=json
```

Preparation runs the application's PHP binary against its Symfony Console in dev/debug mode, captures the ordinary and `--types` service views in private temporary storage, and invokes the installed wiring exporter with the application's Composer autoloader. The worker requires exact `carthage-software/mago:1.68.0` and `byte-kitsune/mago-symfony-wiring:1.3.2`.

Successful preparation activates `<state-dir>/mago/config.toml` and publishes the sanitized container reference and manifest without clearing Symfony caches, profiles, or logs. Freshness checks cover application source, tests, configuration, Composer autoload paths and metadata, SDK and wiring source, and the root Mago config. New files in those source directories count even before Git tracks them. The checks exclude `.env*` files and `config/secrets/`. The packaged Serena graph guard verifies preparation independently using provider-owned code (`php -n`) without loading application PHP.

### Trace a Twig component

After preparation, use the component name as it appears in Twig. For example,
`templates/components/Modal/Trigger.html.twig` maps to `component:Modal:Trigger`.
Explicit PHP component template mappings take precedence over this convention.

```sh
vendor/bin/symple ast twig --kind=component --name=Modal --format=json
vendor/bin/symple ast twig --kind=prop --path=templates/components/Modal.html.twig --format=json
vendor/bin/symple graph impact 'component:Modal' --format=json
vendor/bin/symple intel simulate 'component:Modal' --format=json
```

The component query finds calls and the prop query lists declarations with their
source lines. Static parsing accepts custom functions, filters and tests without
running application extensions. Use Symfony's `lint:twig` to check them against
the application's Twig environment.

If a simulation cannot resolve any of its targets, it returns `status: incomplete`,
`risk_level: unknown` and exit code 2. A partial match also exits 2. Check
`unresolved_targets` before using the impact list. It covers only the resolved
targets and retains any medium, high or critical risk found for those targets.

### Check a route imported from a bundle

When a compiled route could come from a YAML resource import, `intel drift` and
`intel overlay` list a `route_import` blind spot. Check `meta.target` and the
import's `location` against Symfony's `debug:router`. The static reader does
not execute route loaders, so it cannot confirm deletion from that import.

## Diagnose a request

1. Reproduce the failure in the served environment and record its URL, HTTP status, and exact `X-Debug-Token`.
2. Read that exact profile through Mate (`symfony-profiler://profile/<token>`) rather than assuming the newest profile matches.
3. Preserve failed profiles and logs before any explicit cache reset.
4. Trace declarations and callers with Serena/Mago, add a failing regression test, repair the source, and verify a fresh request.

## Browser diagnostics

Run a headless visit from the host with Node.js 20+ and npm or use `--docker`. The standalone
browser manages its own dependencies. Read the capture with the CLI in application PHP.

```sh
vendor/bin/symple-browser --output var/symple/browser-diagnostics.json http://127.0.0.1:8000/
vendor/bin/symple browser-diagnostics var/symple/browser-diagnostics.json --format=json
```

For Mate, read the same file with the following tool. In Docker, share the capture directory
between the host and PHP service as shown in the [browser walkthrough](https://minspec.github.io/symple/onboarding/#share-one-directory-with-the-php-service).

```sh
vendor/bin/mate tools:call symple_browser_diagnostics --path=var/symple/browser-diagnostics.json --format=json
```

Use `--docker` to run Chromium with its packaged system libraries, `--wait-for SELECTOR` for pages that finish rendering after load, and `--output PATH` (ending in `browser-diagnostics.json`) for a custom capture path. Exit codes: `0` for a clean visit, `1` for a visit with findings, and `2` for a command or runtime error.

For application Playwright tests, import `test` and `expect` from the configured `browser-bridge` (default `.symple/browser.mjs`) and run with `PROFILER_COLLECT=1`.

## Native capability metadata

`tools` is blocked by default (`status: incomplete`) without booting application PHP. Pass `--trust-project-code` (Mate: `trustProjectCode=true`) for an authorized checkout to run fixed bounded metadata commands:

| Kind | Listing | Exact detail |
| --- | --- | --- |
| Maker | `php bin/console list make --format=json --no-interaction` | `php bin/console help make:controller --format=json --no-interaction` |
| Mate | `php vendor/bin/mate tools:list --format=json` | `php vendor/bin/mate tools:inspect <exact-name> --format=json` |

## Detach before removing symple

Stop any running Serena provider, review the detachment plan, apply it, and then remove the package:

```sh
vendor/bin/symple detach --format=json
vendor/bin/symple detach --apply --format=json
composer remove --dev minspec/symple
```

A completed apply removes setup-owned integrations recorded in `<state-dir>/setup-ownership.json`, leaves sibling MCP servers and application-owned customizations untouched, neutralizes the Playwright bridge to re-export native `@playwright/test`, and removes any identifiable `symple`-created `vendor` compatibility link.

## CLI command reference

Run `vendor/bin/symple <command> --help` for the installed version. Square brackets indicate inputs the Console parser accepts as optional.

<!-- BEGIN SYMPLE COMMAND REFERENCE -->

### `ast`

Run structural AST queries across PHP (nikic/php-parser), Twig (Twig\Node), and YAML config trees without regex.

- `[<language>]` — php, twig, or yaml
- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory
- `[--kind KIND]` — AST node kind (PHP: class, interface, trait, enum, method, function, attribute, method_call, static_call, new, class_const, string_literal; Twig: block, function, filter, extends, include, import, use, form_theme, component, prop, variable)
- `[--name NAME]` — Symbol, callee, block, function, or YAML key substring filter
- `[--attribute ATTRIBUTE]` — PHP attribute FQCN or short name filter
- `[--extends EXTENDS]` — PHP parent class/interface filter
- `[--implements IMPLEMENTS]` — PHP implemented interface filter
- `[--uses-trait USES-TRAIT]` — PHP trait usage filter
- `[--calls CALLS]` — PHP method/static call name filter
- `[--instantiates INSTANTIATES]` — PHP `new Class` instantiation filter
- `[--key-path KEY-PATH]` — YAML dot-path filter (supports * segment wildcards, e.g. framework.messenger.*)
- `[--value VALUE]` — YAML value substring filter
- `[--path PATH]` — Project-relative file or directory scope (defaults to src, templates, or config)
- `[--limit LIMIT]` — Result limit (1–200)

### `browser-diagnostics`

Read a local browser-diagnostics.json capture with exact Symfony profile URIs.

- `[<path>]` — Project-relative path to browser-diagnostics.json (defaults to extra.symple.browser-output)
- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory

### `detach`

Plan or detach managed integrations before removing minspec/symple.

- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory
- `[--apply]` — Apply the detachment plan after reviewing listed paths

### `docs`

Navigate, search, verify links, find semantic references, and edit project Markdown docs by heading AST without regex.

- `[<action>]` — list, outline, section, search, links, references, replace-section, or insert-section
- `[<query>]` — Search query, semantic target, or heading/slug (when omitted, use --heading/--path)
- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory
- `[--path PATH]` — Project-relative Markdown path (e.g. README.md or docs/CONFIGURATION.md)
- `[--heading HEADING]` — Heading title or slug for section, replace-section, or insert-section
- `[--after AFTER]` — Anchor heading/slug after which insert-section inserts (empty appends)
- `[--body BODY]` — Markdown section body for replace-section or insert-section
- `[--level LEVEL]` — Heading level (1–6) for insert-section
- `[--include-subsections|--no-include-subsections]` — Include child subsections when reading or replacing a section
- `[--broken-only]` — Return only broken internal links and anchors for links action
- `[--limit LIMIT]` — Result limit (1–200)

### `environment`

Inspect development capabilities and optionally probe native entry points.

- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory
- `[--trust-project-code]` — Acknowledge execution of this trusted application and its native tools
- `[--probe]` — Run native entry-point probes; requires --trust-project-code
- `[--runtime RUNTIME]` — native, host, application, or symfony-docker
- `[--compose-service COMPOSE-SERVICE]` — PHP service for symfony-docker
- `[--application-root APPLICATION-ROOT]` — Absolute project path inside the Compose service

### `graph`

Traverse Symple’s 20-kind compiled Symfony semantic graph (services, symbols, routes, templates, events, commands, messages, attributes, entities, permissions, forms, components, config, parameters, translations, stimulus, workflows, firewalls, env_vars, tests) with live doc cross-references.

- `[<action>]` — summary, search, node, neighbors, or impact
- `[<query>]` — Semantic node ID (e.g. route:app_home, service:App\Contract, entity:App\Entity\Order, template:base.html.twig) or search term
- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory
- `[--kind KIND]` — Optional node kind filter: service, symbol, route, template, event, command, message, attribute, entity, permission, form, component, config, parameter, translation, stimulus, workflow, firewall, env_var, or test
- `[--direction DIRECTION]` — Traversal direction for neighbors: in, out, or both
- `[--edge EDGE]` — Optional edge kind filter (repeatable)
- `[--depth DEPTH]` — Traversal depth (1–6; defaults to 1 for neighbors, 3 for impact)
- `[--limit LIMIT]` — Result node limit (1–200)
- `[--no-docs]` — Omit live Markdown doc cross-references on node/neighbors/impact results

### `inspect`

Inspect the selected application metadata and extra.symple configuration.

- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory

### `intel`

Whole-application intelligence: architectural briefing, 12 cross-plane proactive anomaly detectors, bounded-context domain clustering, end-to-end execution traces, pre-flight change simulation, workspace capabilities, impact with unsaved buffers, overlay/drift/calibration, temporal evolution ledger, and invariant gates.

- `[<action>]` — briefing, anomalies, domains, trace, simulate, evolution, invariants, overlay, drift, calibrate, impact, capabilities
- `[<query>]` — Target semantic node ID or file path (for trace, impact or simulate)
- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory
- `[--trust-project-code]` — Acknowledge execution of this trusted application and its native tools
- `[--targets TARGETS]` — Comma-separated semantic node IDs or project-relative file paths for simulate
- `[--buffers BUFFERS]` — JSON object mapping project-relative paths to unsaved buffer contents (for impact, overlay, drift, or calibrate)
- `[--severity SEVERITY]` — Filter anomalies by severity: high, medium, or low
- `[--category CATEGORY]` — Filter anomalies by category (e.g. unprotected_mutating_route, stateful_service_mutation, doc_drift, dependency_cycle)
- `[--depth DEPTH]` — Traversal depth (1–6; defaults to 6 for trace, 3 for simulate and impact)
- `[--limit LIMIT]` — Result limit (1–200 for anomalies; 1–100 for evolution)
- `[--check]` — Enforce architectural invariants (exit code 2 / status=incomplete when violations exist)

### `mate`

Run the installed Symfony AI Mate in the consuming application.

- `[<arguments>...]` — Mate command and its arguments or options

### `prepare`

Refresh sanitized compiled Symfony wiring for Mago/Serena.

- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory
- `[--trust-project-code]` — Acknowledge execution of this trusted application and its native tools

### `refactor`

Zero-regex AST-verified transactional cross-layer refactoring across PHP, Twig, YAML, and Markdown docs (rename-route, rename-template, rename-parameter).

- `<action>` — Planner action from intel capabilities (built-ins: rename-route, rename-template, rename-parameter)
- `<from>` — Existing route name, logical template path, or parameter name
- `<to>` — New route name, logical template path, or parameter name
- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory
- `[--trust-project-code]` — Acknowledge execution of this trusted application and its native tools
- `[--apply]` — Execute the AST-verified transactional refactor on disk (defaults to dry-run preview)
- `[--acknowledge-dynamic]` — Permit apply even when dynamic expressions exist in the semantic graph or AST

### `resolve-service`

Resolve a Symfony service ID, interface alias, or class binding from fresh prepared container facts.

- `<query>` — Symfony service ID, interface FQCN, or class FQCN to resolve
- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory

### `setup`

Plan or configure enabled development modules; preserve existing files.

- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory
- `[--apply]` — Apply the proposed project configuration
- `[--save-project-trust]` — Save execution permission in new Serena bindings for future connections
- `[--client CLIENT]` — none, claude, codex, or custom
- `[--server-name SERVER-NAME]` — Override the MCP server key (defaults to extra.symple.server-name)
- `[--mcp-file MCP-FILE]` — Project-relative MCP config path (required for --client=custom)
- `[--mcp-format MCP-FORMAT]` — json or toml (inferred from client/extension when omitted)
- `[--host-project-root HOST-PROJECT-ROOT]` — Absolute checkout path on the MCP/Docker host when application PHP runs elsewhere

### `tools`

Discover native Maker/Mate metadata by executing trusted project PHP.

- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory
- `[--kind KIND]` — maker or mate
- `[--name NAME]` — Exact name for native parameter definitions
- `[--limit LIMIT]` — List limit (1–50)
- `[--trust-project-code]` — Acknowledge booting this trusted checkout to discover native metadata

<!-- END SYMPLE COMMAND REFERENCE -->
