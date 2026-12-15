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
