<?php

declare(strict_types=1);

namespace Minspec\Symple\Mate;

use Minspec\Symple\Operations;
use Symfony\AI\Mate\Attribute\MateTool;
use Symfony\AI\Mate\Encoding\ResponseEncoder;

final class Capabilities
{
    public function __construct(private readonly Operations $operations, private readonly string $projectRoot)
    {
    }

    #[MateTool('symple_project', description: 'Inspect the bound Symfony application packages, configuration paths and extra.symple settings without booting it.')]
    public function project(): string
    {
        return ResponseEncoder::encodeUntrusted($this->operations->run('inspect', ['project_root' => $this->projectRoot]));
    }

    /**
     * @param bool   $apply            Apply the proposed configuration, preserving application-owned files.
     * @param string $client           none, claude, codex, or custom.
     * @param string $hostProjectRoot  Optional absolute checkout path on the MCP host when PHP uses a different path.
     * @param bool   $saveProjectTrust Save recurring execution permission in new Serena bindings.
     * @param string $serverName       Optional custom MCP server key (defaults to extra.symple.server-name).
     * @param string $mcpFile          Optional project-relative MCP target file (required when client=custom).
     * @param string $mcpFormat        Optional json or toml format for MCP target file.
     */
    #[MateTool('symple_setup', description: 'Preview or apply configurable Symfony development tooling setup (Mago, Serena, Browser, Profiler) while preserving existing files.')]
    public function setup(
        bool $apply = false,
        string $client = 'none',
        string $hostProjectRoot = '',
        bool $saveProjectTrust = false,
        string $serverName = '',
        string $mcpFile = '',
        string $mcpFormat = '',
    ): string {
        return ResponseEncoder::encodeUntrusted($this->operations->run('setup', [
            'project_root' => $this->projectRoot,
            'apply' => $apply,
            'client' => $client,
            'host_project_root' => $hostProjectRoot,
            'save_project_trust' => $saveProjectTrust,
            'server_name' => $serverName,
            'mcp_file' => $mcpFile,
            'mcp_format' => $mcpFormat,
        ]));
    }

    /** @param bool $apply Apply the reviewed changes to the bound application. */
    #[MateTool('symple_detach', description: 'Plan or detach symple managed integrations before removing the Composer package.')]
    public function detach(bool $apply = false): string
    {
        return ResponseEncoder::encodeUntrusted($this->operations->run('detach', ['project_root' => $this->projectRoot, 'apply' => $apply]));
    }

    /**
     * @param bool   $trustProjectCode Acknowledge execution of project entry points and the selected Compose service.
     * @param string $runtime          native, host, application, or symfony-docker (from the host).
     * @param string $composeService   PHP service for symfony-docker.
     * @param string $applicationRoot  Application directory inside that service.
     */
    #[MateTool('symple_environment', description: 'Inspect enabled development capabilities and preparation state.')]
    public function environment(
        bool $probe = false,
        bool $trustProjectCode = false,
        string $runtime = 'native',
        string $composeService = 'php',
        string $applicationRoot = '/app',
    ): string {
        return ResponseEncoder::encodeUntrusted($this->operations->run('environment', [
            'project_root' => $this->projectRoot,
            'probe' => $probe,
            'runtime' => $runtime,
            'compose_service' => $composeService,
            'application_root' => $applicationRoot,
            'trust_project_code' => $trustProjectCode,
        ]));
    }

    /** @param bool $trustProjectCode Acknowledge authorized application execution for compiled Symfony facts. */
    #[MateTool('symple_prepare', description: 'Refresh sanitized Symfony dev-container wiring for Mago/Serena without clearing request profiles or logs.')]
    public function prepare(bool $trustProjectCode = false): string
    {
        return ResponseEncoder::encodeUntrusted($this->operations->run('prepare', [
            'project_root' => $this->projectRoot,
            'trust_project_code' => $trustProjectCode,
        ]));
    }

    /** @param string $query Symfony service ID, interface FQCN, or concrete class FQCN to resolve. */
    #[MateTool('symple_resolve_service', description: 'Resolve a Symfony service ID, interface alias, or class binding from freshness-verified compiled container facts without booting application PHP.')]
    public function resolveService(string $query): string
    {
        return ResponseEncoder::encodeUntrusted($this->operations->run('resolve-service', [
            'project_root' => $this->projectRoot,
            'query' => $query,
        ]));
    }

    /**
     * @param string $action      Graph action: summary, search, node, neighbors, or impact (blast radius).
     * @param string $query       Semantic node ID (e.g. route:app_home, service:App\Contract, entity:App\Entity\Order, template:base.html.twig, config:config/packages/framework.yaml#framework) or search substring.
     * @param string $kind        Optional node kind filter: service, symbol, route, template, event, command, message, attribute, entity, permission, form, component, config, parameter, translation, stimulus, workflow, firewall, env_var, or test.
     * @param string $direction   Traversal direction for neighbors: in, out, or both.
     * @param string $edgeKinds   Optional comma-separated edge kinds (e.g. injects,aliases,calls,handled_by,renders,extends,references_route,listens_to,has_attribute,relates_to,requires_permission,uses_form,uses_component,configures,uses_translation,uses_stimulus,governs_entity,governed_by_firewall,uses_env_var,tests_target).
     * @param int    $depth       Traversal depth (1-6; 0 uses action default: 1 for neighbors, 3 for impact).
     * @param int    $limit       Maximum nodes returned (1-200).
     * @param bool   $includeDocs Include live Markdown documentation cross-references on node/neighbors/impact results.
     */
    #[MateTool('symple_graph', description: 'Traverse the 20-kind compiled Symfony semantic graph by node ID (services, symbols, routes, templates, events, commands, messages, attributes, entities, permissions, forms, components, config, parameters, translations, stimulus, workflows, firewalls, env_vars, tests) with live doc cross-references, without regex scanning or cursor offsets.')]
    public function graph(
        string $action = 'summary',
        string $query = '',
        string $kind = '',
        string $direction = 'both',
        string $edgeKinds = '',
        int $depth = 0,
        int $limit = 50,
        bool $includeDocs = true,
    ): string {
        $edges = '' === trim($edgeKinds) ? [] : array_values(array_filter(array_map('trim', explode(',', $edgeKinds)), static fn (string $v): bool => '' !== $v));

        return ResponseEncoder::encodeUntrusted($this->operations->run('graph', [
            'project_root' => $this->projectRoot,
            'action' => $action,
            'query' => $query,
            'kind' => $kind,
            'direction' => $direction,
            'edge_kinds' => $edges,
            'depth' => 0 === $depth ? '' : $depth,
            'limit' => $limit,
            'include_docs' => $includeDocs,
        ]));
    }

    /**
     * @param string    $action             Docs action: list, outline, section, search, links, references, replace-section, or insert-section.
     * @param string    $path               Project-relative Markdown path (e.g. README.md or docs/CONFIGURATION.md).
     * @param string    $query              Search query, semantic target, or heading/slug.
     * @param string    $heading            Heading title or slug for section, replace-section, or insert-section.
     * @param string    $after              Anchor heading/slug after which insert-section inserts.
     * @param string    $body               Markdown body content for replace-section or insert-section.
     * @param int       $level              Heading level (1-6; 0 inherits anchor level or defaults to 2) for insert-section.
     * @param bool|null $includeSubsections Include child subsections for section or replace-section (null defaults to true for section, false for replace-section).
     * @param bool      $brokenOnly         Return only broken internal links/anchors for links action.
     * @param int       $limit              Maximum matches returned (1-200).
     */
    #[MateTool('symple_docs', description: 'Navigate, search, verify links/anchors, find semantic references, and edit project Markdown documentation by heading AST without regex.')]
    public function docs(
        string $action = 'list',
        string $path = '',
        string $query = '',
        string $heading = '',
        string $after = '',
        string $body = '',
        int $level = 0,
        ?bool $includeSubsections = null,
        bool $brokenOnly = false,
        int $limit = 30,
    ): string {
        return ResponseEncoder::encodeUntrusted($this->operations->run('docs', [
            'project_root' => $this->projectRoot,
            'action' => $action,
            'path' => $path,
            'query' => $query,
            'heading' => $heading,
            'after' => $after,
            'body' => $body,
            'level' => 0 === $level ? '' : $level,
            'include_subsections' => $includeSubsections,
            'broken_only' => $brokenOnly,
            'limit' => $limit,
        ]));
    }

    /**
     * @param string $language     Target AST language: php, twig, or yaml.
     * @param string $kind         AST node kind filter (PHP: class, interface, trait, enum, method, function, attribute, method_call, static_call, new, class_const, string_literal; Twig: block, function, filter, extends, include, import, use, form_theme, component, prop, variable).
     * @param string $name         Symbol, callee, block, function, or YAML key substring filter.
     * @param string $attribute    PHP attribute FQCN or short name filter.
     * @param string $extends      PHP parent class/interface filter.
     * @param string $implements   PHP implemented interface filter.
     * @param string $usesTrait    PHP trait usage filter.
     * @param string $calls        PHP method/static call name filter.
     * @param string $instantiates PHP `new Class` instantiation filter.
     * @param string $keyPath      YAML dot-path filter (supports * segment wildcards).
     * @param string $value        YAML value substring filter.
     * @param string $path         Project-relative file or directory scope.
     * @param int    $limit        Maximum matches returned (1-200).
     */
    #[MateTool('symple_ast', description: 'Run structural AST queries across PHP (nikic/php-parser), Twig (Twig\\Node), and YAML config trees without regex.')]
    public function ast(
        string $language = 'php',
        string $kind = '',
        string $name = '',
        string $attribute = '',
        string $extends = '',
        string $implements = '',
        string $usesTrait = '',
        string $calls = '',
        string $instantiates = '',
        string $keyPath = '',
        string $value = '',
        string $path = '',
        int $limit = 50,
    ): string {
        return ResponseEncoder::encodeUntrusted($this->operations->run('ast', [
            'project_root' => $this->projectRoot,
            'language' => $language,
            'kind' => $kind,
            'name' => $name,
            'attribute' => $attribute,
            'extends' => $extends,
            'implements' => $implements,
            'uses_trait' => $usesTrait,
            'calls' => $calls,
            'instantiates' => $instantiates,
            'key_path' => $keyPath,
            'value' => $value,
            'path' => $path,
            'limit' => $limit,
        ]));
    }

    /**
     * @param string $action   Intelligence action: briefing, anomalies, domains, trace, simulate, evolution, invariants, impact, capabilities, overlay, drift, or calibrate.
     * @param string $query    Target semantic node ID or file path (for trace, impact or simulate).
     * @param string $targets  Comma-separated semantic node IDs or project-relative file paths for simulate.
     * @param string $buffers  Optional JSON object mapping project-relative paths to unsaved buffer contents (for impact, overlay, drift, or calibrate).
     * @param string $severity Optional severity filter for anomalies: high, medium, or low.
     * @param string $category Optional category filter for anomalies (e.g. unprotected_mutating_route, stateful_service_mutation, doc_drift, dependency_cycle).
     * @param int    $depth    Traversal depth (1-6; 0 uses action default: 6 for trace, 3 for simulate and impact).
     * @param int    $limit    Maximum results (0 uses action default: 50 for anomalies, 10 for evolution).
     * @param bool   $check    Enforce architectural invariants (returns status=incomplete when violations exist).
     * @param bool $trustProjectCode Allow configured workspace extensions to execute for this call.
     */
    #[MateTool('symple_intel', description: 'Proactive whole-application intelligence: architectural briefing, 12 cross-plane anomaly detectors, bounded-context domain clustering, full multi-layer execution traces, pre-flight change simulation with exact required tests, workspace capabilities, impact with unsaved buffers, overlays/drift/calibration, temporal evolution deltas, and architectural invariant gates.')]
    public function intel(
        string $action = 'briefing',
        string $query = '',
        string $targets = '',
        string $buffers = '',
        string $severity = '',
        string $category = '',
        int $depth = 0,
        int $limit = 0,
        bool $check = false,
        bool $trustProjectCode = false,
    ): string {
        $args = [
            'project_root' => $this->projectRoot,
            'trust_project_code' => $trustProjectCode,
            'action' => $action,
            'query' => $query,
            'targets' => $targets,
            'buffers' => $buffers,
            'severity' => $severity,
            'category' => $category,
            'check' => $check,
        ];
        if (0 !== $depth) {
            $args['depth'] = $depth;
        }
        if (0 !== $limit) {
            $args['limit'] = $limit;
        }

        return ResponseEncoder::encodeUntrusted($this->operations->run('intel', $args));
    }

    /**
     * @param string $action             Planner action listed by intel capabilities.
     * @param string $from               Existing route name, logical template path, or parameter name.
     * @param string $to                 New route name, logical template path, or parameter name.
     * @param bool   $apply              Apply edits transactionally to disk (false returns AST-verified dry-run preview).
     * @param bool   $acknowledgeDynamic Allow apply when dynamic expressions exist in the semantic graph or AST.
     * @param bool $trustProjectCode Allow configured workspace extensions to execute for this call.
     */
    #[MateTool('symple_refactor', description: 'Zero-regex AST-verified transactional cross-layer refactoring across PHP, Twig, YAML, and Markdown docs (rename-route, rename-template, rename-parameter). Defaults to dry-run preview.')]
    public function refactor(
        string $action,
        string $from,
        string $to,
        bool $apply = false,
        bool $acknowledgeDynamic = false,
        bool $trustProjectCode = false,
    ): string {
        return ResponseEncoder::encodeUntrusted($this->operations->run('refactor', [
            'project_root' => $this->projectRoot,
            'trust_project_code' => $trustProjectCode,
            'action' => $action,
            'from' => $from,
            'to' => $to,
            'apply' => $apply,
            'acknowledge_dynamic' => $acknowledgeDynamic,
        ]));
    }

    /** @param string $path Optional path to browser-diagnostics.json relative to the bound project. */
    #[MateTool('symple_browser_diagnostics', description: 'Read a local browser diagnostics capture with page errors, failed requests, and exact Symfony profile URIs.')]
    public function browserDiagnostics(string $path = ''): string
    {
        return ResponseEncoder::encodeUntrusted($this->operations->run('browser-diagnostics', [
            'project_root' => $this->projectRoot,
            'path' => $path,
        ]));
    }

    /**
     * @param string $kind             maker or mate
     * @param string $name             Empty lists capabilities; an exact name returns native parameter definitions.
     * @param bool   $trustProjectCode Acknowledge booting the bound project and executing its PHP/autoload code.
     */
    #[MateTool('symple_tools', description: 'Discover Maker/Mate metadata by booting the bound project. Requires trustProjectCode=true.')]
    public function tools(string $kind = 'maker', string $name = '', int $limit = 20, bool $trustProjectCode = false): string
    {
        return ResponseEncoder::encodeUntrusted($this->operations->run('tools', [
            'project_root' => $this->projectRoot,
            'kind' => $kind,
            'name' => $name,
            'limit' => $limit,
            'trust_project_code' => $trustProjectCode,
        ]));
    }
}
