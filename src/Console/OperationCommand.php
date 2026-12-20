<?php

declare(strict_types=1);

namespace Minspec\Symple\Console;

use Minspec\Symple\Operations;
use Symfony\Component\Console\Command\Command;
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
            'graph' => 'Traverse Symple’s prepared Symfony semantic graph (services, symbols, routes, templates, events, commands, messages, attributes).',
            'tools' => 'Discover native Maker/Mate metadata by executing trusted project PHP.',
            'browser-diagnostics' => 'Read a local browser-diagnostics.json capture with exact Symfony profile URIs.',
        })->addOption('format', null, InputOption::VALUE_REQUIRED, 'text or json', 'text')
          ->addOption('project-root', null, InputOption::VALUE_REQUIRED, 'Explicit application directory; defaults to current directory', getcwd());

        if (in_array($this->operation, ['environment', 'prepare'], true)) {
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
                ->addArgument('query', InputArgument::OPTIONAL, 'Semantic node ID (e.g. route:app_home, service:App\\Contract, template:base.html.twig) or search term', '')
                ->addOption('kind', null, InputOption::VALUE_REQUIRED, 'Optional node kind filter: service, symbol, route, template, event, command, message, or attribute', '')
                ->addOption('direction', null, InputOption::VALUE_REQUIRED, 'Traversal direction for neighbors: in, out, or both', 'both')
                ->addOption('edge', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Optional edge kind filter (repeatable)', [])
                ->addOption('depth', null, InputOption::VALUE_REQUIRED, 'Traversal depth (1–6; defaults to 1 for neighbors, 3 for impact)', '')
                ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Result node limit (1–200)', 50);
        }
        if ('browser-diagnostics' === $this->operation) {
            $this->addArgument('path', InputArgument::OPTIONAL, 'Project-relative path to browser-diagnostics.json (defaults to extra.symple.browser-output)', '');
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $arguments = [];
        foreach ([
            'project-root', 'kind', 'name', 'limit', 'trust-project-code', 'save-project-trust', 'apply',
            'client', 'server-name', 'mcp-file', 'mcp-format', 'host-project-root', 'probe', 'runtime',
            'compose-service', 'application-root', 'direction', 'depth',
        ] as $name) {
            if ($this->getDefinition()->hasOption($name)) {
                $arguments[str_replace('-', '_', $name)] = $input->getOption($name);
            }
        }
        if ($this->getDefinition()->hasOption('edge')) {
            $arguments['edge_kinds'] = $input->getOption('edge');
        }
        if ($this->getDefinition()->hasArgument('action')) {
            $arguments['action'] = (string) $input->getArgument('action');
        }
        if ($this->getDefinition()->hasArgument('query')) {
            $arguments['query'] = (string) $input->getArgument('query');
        }
        if ($this->getDefinition()->hasArgument('path')) {
            $arguments['path'] = (string) $input->getArgument('path');
        }
        $format = $input->getOption('format');
        $invalid = !in_array($format, ['text', 'json'], true);
        if (isset($arguments['limit']) && false === filter_var($arguments['limit'], FILTER_VALIDATE_INT)) {
            $invalid = true;
        }
        if (isset($arguments['depth']) && '' !== $arguments['depth'] && false === filter_var($arguments['depth'], FILTER_VALIDATE_INT)) {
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
