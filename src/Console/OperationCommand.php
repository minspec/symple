<?php

declare(strict_types=1);

namespace Minspec\Symple\Console;

use Minspec\Symple\ApplicationIntelligence;
use Minspec\Symple\Operations;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class OperationCommand extends Command
{
    public function __construct(private readonly Operations $operations, private readonly string $operation)
    {
        parent::__construct($operation);
    }

    protected function configure(): void
    {
        $this->setDescription(match ($this->operation) {
            'inspect' => 'Inspect the selected application metadata and extra.symple configuration.',
            'setup' => 'Plan or configure enabled development modules; preserve existing files.',
            'detach' => 'Plan or detach managed integrations before removing minspec/symple.',
            'environment' => 'Inspect development capabilities and optionally probe native entry points.',
            'prepare' => 'Refresh sanitized compiled Symfony wiring for Mago/Serena.',
            'resolve-service' => 'Resolve a Symfony service ID, interface alias, or class binding from fresh prepared container facts.',
            'graph' => 'Traverse Symple’s 20-kind compiled Symfony semantic graph (services, symbols, routes, templates, events, commands, messages, attributes, entities, permissions, forms, components, config, parameters, translations, stimulus, workflows, firewalls, env_vars, tests) with live doc cross-references.',
            'docs' => 'Navigate, search, verify links, find semantic references, and edit project Markdown docs by heading AST without regex.',
            'ast' => 'Run structural AST queries across PHP (nikic/php-parser), Twig (Twig\\Node), and YAML config trees without regex.',
            'intel' => 'Whole-application intelligence: architectural briefing, 12 cross-plane proactive anomaly detectors, bounded-context domain clustering, end-to-end execution traces, pre-flight change simulation, workspace capabilities, impact with unsaved buffers, overlay/drift/calibration, temporal evolution ledger, and invariant gates.',
            'refactor' => 'Zero-regex AST-verified transactional cross-layer refactoring across PHP, Twig, YAML, and Markdown docs (rename-route, rename-template, rename-parameter).',
            'tools' => 'Discover native Maker/Mate metadata by executing trusted project PHP.',
            'browser-diagnostics' => 'Read a local browser-diagnostics.json capture with exact Symfony profile URIs.',
        })->addOption('format', null, InputOption::VALUE_REQUIRED, 'text or json', 'text', ['text', 'json'])
          ->addOption('project-root', null, InputOption::VALUE_REQUIRED, 'Explicit application directory; defaults to current directory', getcwd());

        if (in_array($this->operation, ['environment', 'prepare', 'intel', 'refactor'], true)) {
            $this->addOption('trust-project-code', null, InputOption::VALUE_NONE, 'Acknowledge execution of this trusted application and its native tools');
        }
        if ('setup' === $this->operation) {
            $this->addOption('apply', null, InputOption::VALUE_NONE, 'Apply the proposed project configuration')
                ->addOption('save-project-trust', null, InputOption::VALUE_NONE, 'Save execution permission in new Serena bindings for future connections')
                ->addOption('client', null, InputOption::VALUE_REQUIRED, 'none, claude, codex, or custom', 'none')
                ->addOption('server-name', null, InputOption::VALUE_REQUIRED, 'Override the MCP server key (defaults to extra.symple.server-name)', '')
                ->addOption('mcp-file', null, InputOption::VALUE_REQUIRED, 'Project-relative MCP config path (required for --client=custom)', '')
                ->addOption('mcp-format', null, InputOption::VALUE_REQUIRED, 'json or toml (inferred from client/extension when omitted)', '')
                ->addOption('host-project-root', null, InputOption::VALUE_REQUIRED, 'Absolute checkout path on the MCP/Docker host when application PHP runs elsewhere', '');
        }
        if ('detach' === $this->operation) {
            $this->addOption('apply', null, InputOption::VALUE_NONE, 'Apply the detachment plan after reviewing listed paths');
        }
        if ('environment' === $this->operation) {
            $this->addOption('probe', null, InputOption::VALUE_NONE, 'Run native entry-point probes; requires --trust-project-code')
                ->addOption('runtime', null, InputOption::VALUE_REQUIRED, 'native, host, application, or symfony-docker', 'native')
                ->addOption('compose-service', null, InputOption::VALUE_REQUIRED, 'PHP service for symfony-docker', 'php')
                ->addOption('application-root', null, InputOption::VALUE_REQUIRED, 'Absolute project path inside the Compose service', '/app');
        }
        if ('tools' === $this->operation) {
            $this->addOption('kind', null, InputOption::VALUE_REQUIRED, 'maker or mate', 'maker')
                ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Exact name for native parameter definitions', '')
                ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'List limit (1–50)', 20)
                ->addOption('trust-project-code', null, InputOption::VALUE_NONE, 'Acknowledge booting this trusted checkout to discover native metadata');
        }
        if ('resolve-service' === $this->operation) {
            $this->addArgument('query', InputArgument::REQUIRED, 'Symfony service ID, interface FQCN, or class FQCN to resolve');
        }
        if ('graph' === $this->operation) {
            $this->addArgument('action', InputArgument::OPTIONAL, 'summary, search, node, neighbors, or impact', 'summary')
                ->addArgument('query', InputArgument::OPTIONAL, 'Semantic node ID (e.g. route:app_home, service:App\\Contract, entity:App\\Entity\\Order, template:base.html.twig) or search term', '')
                ->addOption('kind', null, InputOption::VALUE_REQUIRED, 'Optional node kind filter: service, symbol, route, template, event, command, message, attribute, entity, permission, form, component, config, parameter, translation, stimulus, workflow, firewall, env_var, or test', '')
                ->addOption('direction', null, InputOption::VALUE_REQUIRED, 'Traversal direction for neighbors: in, out, or both', 'both')
                ->addOption('edge', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Optional edge kind filter (repeatable)', [])
                ->addOption('depth', null, InputOption::VALUE_REQUIRED, 'Traversal depth (1–6; defaults to 1 for neighbors, 3 for impact)', '')
                ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Result node limit (1–200)', 50)
                ->addOption('no-docs', null, InputOption::VALUE_NONE, 'Omit live Markdown doc cross-references on node/neighbors/impact results');
        }
        if ('docs' === $this->operation) {
            $this->addArgument('action', InputArgument::OPTIONAL, 'list, outline, section, search, links, references, replace-section, or insert-section', 'list')
                ->addArgument('query', InputArgument::OPTIONAL, 'Search query, semantic target, or heading/slug (when omitted, use --heading/--path)', '')
                ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Project-relative Markdown path (e.g. README.md or docs/CONFIGURATION.md)', '')
                ->addOption('heading', null, InputOption::VALUE_REQUIRED, 'Heading title or slug for section, replace-section, or insert-section', '')
                ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Anchor heading/slug after which insert-section inserts (empty appends)', '')
                ->addOption('body', null, InputOption::VALUE_REQUIRED, 'Markdown section body for replace-section or insert-section', '')
                ->addOption('level', null, InputOption::VALUE_REQUIRED, 'Heading level (1–6) for insert-section', '')
                ->addOption('include-subsections', null, InputOption::VALUE_NEGATABLE, 'Include child subsections when reading or replacing a section')
                ->addOption('broken-only', null, InputOption::VALUE_NONE, 'Return only broken internal links and anchors for links action')
                ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Result limit (1–200)', 30);
        }
        if ('ast' === $this->operation) {
            $this->addArgument('language', InputArgument::OPTIONAL, 'php, twig, or yaml', 'php', ['php', 'twig', 'yaml'])
                ->addOption('kind', null, InputOption::VALUE_REQUIRED, 'AST node kind (PHP: class, interface, trait, enum, method, function, attribute, method_call, static_call, new, class_const, string_literal; Twig: block, function, filter, extends, include, import, use, form_theme, component, prop, variable)', '')
                ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Symbol, callee, block, function, or YAML key substring filter', '')
                ->addOption('attribute', null, InputOption::VALUE_REQUIRED, 'PHP attribute FQCN or short name filter', '')
                ->addOption('extends', null, InputOption::VALUE_REQUIRED, 'PHP parent class/interface filter', '')
                ->addOption('implements', null, InputOption::VALUE_REQUIRED, 'PHP implemented interface filter', '')
                ->addOption('uses-trait', null, InputOption::VALUE_REQUIRED, 'PHP trait usage filter', '')
                ->addOption('calls', null, InputOption::VALUE_REQUIRED, 'PHP method/static call name filter', '')
                ->addOption('instantiates', null, InputOption::VALUE_REQUIRED, 'PHP `new Class` instantiation filter', '')
                ->addOption('key-path', null, InputOption::VALUE_REQUIRED, 'YAML dot-path filter (supports * segment wildcards, e.g. framework.messenger.*)', '')
                ->addOption('value', null, InputOption::VALUE_REQUIRED, 'YAML value substring filter', '')
                ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Project-relative file or directory scope (defaults to src, templates, or config)', '')
                ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Result limit (1–200)', 50);
        }
        if ('intel' === $this->operation) {
            $this->addArgument('action', InputArgument::OPTIONAL, implode(', ', ApplicationIntelligence::VALID_ACTIONS), 'briefing')
                ->addArgument('query', InputArgument::OPTIONAL, 'Target semantic node ID or file path (for trace, impact or simulate)', '')
                ->addOption('targets', null, InputOption::VALUE_REQUIRED, 'Comma-separated semantic node IDs or project-relative file paths for simulate', '')
                ->addOption('buffers', null, InputOption::VALUE_REQUIRED, 'JSON object mapping project-relative paths to unsaved buffer contents (for impact, overlay, drift, or calibrate)', '')
                ->addOption('severity', null, InputOption::VALUE_REQUIRED, 'Filter anomalies by severity: high, medium, or low', '')
                ->addOption('category', null, InputOption::VALUE_REQUIRED, 'Filter anomalies by category (e.g. unprotected_mutating_route, stateful_service_mutation, doc_drift, dependency_cycle)', '')
                ->addOption('depth', null, InputOption::VALUE_REQUIRED, 'Traversal depth (1–6; defaults to 6 for trace, 3 for simulate and impact)', '')
                ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Result limit (1–200 for anomalies; 1–100 for evolution)', '')
                ->addOption('check', null, InputOption::VALUE_NONE, 'Enforce architectural invariants (exit code 2 / status=incomplete when violations exist)');
        }
        if ('refactor' === $this->operation) {
            $this->addArgument('action', InputArgument::REQUIRED, 'Planner action from intel capabilities (built-ins: rename-route, rename-template, rename-parameter)')
                ->addArgument('from', InputArgument::REQUIRED, 'Existing route name, logical template path, or parameter name')
                ->addArgument('to', InputArgument::REQUIRED, 'New route name, logical template path, or parameter name')
                ->addOption('apply', null, InputOption::VALUE_NONE, 'Execute the AST-verified transactional refactor on disk (defaults to dry-run preview)')
                ->addOption('acknowledge-dynamic', null, InputOption::VALUE_NONE, 'Permit apply even when dynamic expressions exist in the semantic graph or AST');
        }
        if ('browser-diagnostics' === $this->operation) {
            $this->addArgument('path', InputArgument::OPTIONAL, 'Project-relative path to browser-diagnostics.json (defaults to extra.symple.browser-output)', '');
        }
    }

    #[\Override]
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        parent::complete($input, $suggestions);
        if ($input->mustSuggestOptionValuesFor('project-root') || $input->mustSuggestOptionValuesFor('host-project-root')) {
            $suggestions->suggestDirectories();
        } elseif ($input->mustSuggestOptionValuesFor('path') || $input->mustSuggestOptionValuesFor('mcp-file')
            || $input->mustSuggestArgumentValuesFor('path')) {
            $suggestions->suggestPaths();
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $arguments = [];
        foreach ([
            'project-root', 'kind', 'name', 'limit', 'trust-project-code', 'save-project-trust', 'apply',
            'client', 'server-name', 'mcp-file', 'mcp-format', 'host-project-root', 'probe', 'runtime',
            'compose-service', 'application-root', 'direction', 'depth', 'path', 'heading', 'after', 'body',
            'level', 'include-subsections', 'broken-only', 'attribute', 'extends', 'implements', 'uses-trait', 'calls', 'instantiates',
            'key-path', 'value', 'targets', 'buffers', 'severity', 'category', 'check', 'acknowledge-dynamic',
        ] as $name) {
            if ($this->getDefinition()->hasOption($name)) {
                $arguments[str_replace('-', '_', $name)] = $input->getOption($name);
            }
        }
        if ($this->getDefinition()->hasOption('no-docs')) {
            $arguments['include_docs'] = !$input->getOption('no-docs');
        }
        if ($this->getDefinition()->hasOption('edge')) {
            $arguments['edge_kinds'] = $input->getOption('edge');
        }
        if ($this->getDefinition()->hasArgument('action')) {
            $arguments['action'] = (string) $input->getArgument('action');
        }
        if ($this->getDefinition()->hasArgument('language')) {
            $arguments['language'] = (string) $input->getArgument('language');
        }
        if ($this->getDefinition()->hasArgument('query')) {
            $arguments['query'] = (string) $input->getArgument('query');
        }
        if ($this->getDefinition()->hasArgument('path')) {
            $arguments['path'] = (string) $input->getArgument('path');
        }
        if ($this->getDefinition()->hasArgument('from')) {
            $arguments['from'] = (string) $input->getArgument('from');
        }
        if ($this->getDefinition()->hasArgument('to')) {
            $arguments['to'] = (string) $input->getArgument('to');
        }
        $format = $input->getOption('format');
        $invalid = !in_array($format, ['text', 'json'], true);
        if (isset($arguments['limit']) && '' !== $arguments['limit'] && false === filter_var($arguments['limit'], FILTER_VALIDATE_INT)) {
            $invalid = true;
        }
        if (isset($arguments['limit']) && '' === $arguments['limit']) {
            unset($arguments['limit']);
        }
        if (isset($arguments['depth']) && '' !== $arguments['depth'] && false === filter_var($arguments['depth'], FILTER_VALIDATE_INT)) {
            $invalid = true;
        }
        if (isset($arguments['depth']) && '' === $arguments['depth']) {
            unset($arguments['depth']);
        }
        if (isset($arguments['level']) && '' !== $arguments['level'] && false === filter_var($arguments['level'], FILTER_VALIDATE_INT)) {
            $invalid = true;
        }
        $result = $invalid
            ? ['operation' => $this->operation, 'status' => 'failed', 'summary' => 'Use --format=text|json and an integer limit.', 'error' => ['type' => 'invalid_input'], 'changes' => []]
            : $this->operations->run($this->operation, $arguments);

        if ('json' === $format) {
            $output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        } else {
            $output->writeln(strtoupper($result['status']).': '.$result['summary'], OutputInterface::OUTPUT_RAW);
            if (isset($result['data'])) {
                $output->writeln(json_encode($result['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            }
        }
        if ('failed' === $result['status']) {
            return Command::FAILURE;
        }
        if ('incomplete' === $result['status']) {
            return 2;
        }

        return Command::SUCCESS;
    }
}
