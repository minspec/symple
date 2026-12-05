<?php

declare(strict_types=1);

namespace Xormania\SymfonyDev;

use Xormania\SymfonyDev\Preparation\ProjectPath;

/**
 * Configures a Symfony application's opted-in dev modules without overwriting existing files.
 * Supports arbitrary MCP target files/formats and configurable server names to avoid collisions.
 */
final class EnvironmentSetup
{
    private readonly ApplicationFiles $files;
    private readonly SetupOwnership $ownership;

    public function __construct(
        private readonly ProjectInspector $inspector,
        private readonly SymfonyPreparation $preparation,
    ) {
        $this->files = new ApplicationFiles($inspector);
        $this->ownership = new SetupOwnership($this->files);
    }

    public function setup(
        string $directory,
        bool $apply = false,
        string $client = 'none',
        string $hostProjectRoot = '',
        bool $saveProjectTrust = false,
        string $serverName = '',
        string $mcpFile = '',
        string $mcpFormat = '',
    ): array {
        if (!in_array($client, ['none', 'claude', 'codex', 'custom'], true)) {
            throw new \InvalidArgumentException('Choose client none, claude, codex, or custom.');
        }
        $lock = $apply ? ApplicationFiles::lockProject($this->inspector->root($directory)) : null;
        $project = $this->files->project($directory);
        $root = $project['root'];
        $plan = $this->plan($project, $client, $hostProjectRoot, $saveProjectTrust, $serverName, $mcpFile, $mcpFormat);
        if (!$apply) {
            return $this->result($project, $plan, 'plan', []);
        }
        $application = $this->files->apply($root, $plan['files']);
        if (null !== $application['error']) {
            return [
                'status' => 'failed',
                'summary' => 'Setup could not finish writing configuration. Review the reported changes and filesystem permissions before retrying.',
                'root' => $root,
                'changes' => $application['changes'],
                'executions' => [],
                'next_steps' => ['Run setup again to inspect the current state. Successfully created files are preserved.'],
            ];
        }

        return $this->result($project, $plan, 'apply', $application['changes']);
    }

    public function detach(string $directory, bool $apply = false): array
    {
        $project = $this->files->project($directory);

        return $this->ownership->detach($project['root'], $project['config'], $apply);
    }

    public function dependencies(array $project): array
    {
        return DevelopmentDependencies::evaluate($project);
    }

    private function plan(
        array $project,
        string $client,
        string $hostProjectRoot,
        bool $saveProjectTrust,
        string $serverNameOverride,
        string $mcpFileOverride,
        string $mcpFormatOverride,
    ): array {
        $root = $project['root'];
        /** @var Config $config */
        $config = $project['config'];
        $prepPaths = $config->preparationPaths();

        $serverName = '' !== $serverNameOverride ? $serverNameOverride : $config->serverName;
        Config::assertServerName($serverName);

        $paths = array_values(array_filter(['src', 'tests', 'templates'], static fn (string $path): bool => is_dir($root.'/'.$path)));
        if ([] === $paths) {
            $paths = ['src'];
        }
        $quotedPaths = implode(', ', array_map(static fn (string $path): string => json_encode($path, JSON_THROW_ON_ERROR), $paths));
        $vendor = json_encode($project['vendor'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $phpTarget = (string) ($project['composer']['config']['platform']['php'] ?? PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION);
        if (!preg_match('/^(\d+\.\d+)(?:\.\d+)?$/', $phpTarget, $match)) {
            throw new \InvalidArgumentException('Composer config.platform.php must be a concrete PHP version for generated Mago configuration.');
        }
        $phpTarget = $match[1];
        $bindingRoot = '' === $hostProjectRoot ? $root : $this->hostRoot($hostProjectRoot);
        $binding = [
            'root' => $bindingRoot,
            'server_name' => $serverName,
            'source' => '' === $hostProjectRoot ? 'current_runtime' : 'explicit_host',
            'verified' => false,
            'requested_saved_project_trust' => $saveProjectTrust,
        ];

        $serverArgs = ['--project-root', $bindingRoot];
        if (Config::DEFAULT_MAGO_CONFIG !== $config->magoConfig) {
            $serverArgs[] = '--config';
            $serverArgs[] = $config->magoConfig;
        }
        if ($saveProjectTrust) {
            $serverArgs[] = '--trust-project-code';
        }
        $serverArgs[] = 'serena';
        $servers = [
            $serverName => ['command' => $bindingRoot.'/'.$project['bin'].'/symfony-dev-mago', 'args' => $serverArgs],
        ];

        $templates = [];
        $managed = [];

        if ($config->moduleEnabled('mago')) {
            $mago = 'version = "'.SymfonyPreparation::REQUIREMENTS['carthage-software/mago'].'"'."\n"
                .'php-version = "'.$phpTarget."\"\n"
                .'extends = '.json_encode($prepPaths['config'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n\n"
                ."[source]\npaths = [".$quotedPaths."]\nincludes = [".$vendor."]\n";
            $templates[$config->magoConfig] = $mago;
            $managed[$config->magoConfig] = ['kind' => 'mago'];
            foreach ($this->preparation->configurationFiles($project['vendor'], $config->stateDir) as $path => $content) {
                $templates[$path] = $content;
            }
            $managed[$prepPaths['config']] = ['kind' => 'mago_config'];
            $managed[$prepPaths['worker']] = ['kind' => 'worker'];
        }

        if ($config->moduleEnabled('browser')) {
            $bridgeDepth = substr_count($config->browserBridge, '/');
            $prefix = $bridgeDepth > 0 ? str_repeat('../', $bridgeDepth) : './';
            $browserImport = $prefix.$project['vendor'].'/xormania/symfony-dev/resources/browser/diagnostics.mjs';
            $templates[$config->browserBridge] = "import { test as base, expect } from '@playwright/test';\n"
                .'import { recordBrowserDiagnostics } from '.json_encode($browserImport, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).";\n\n"
                ."export const test = base.extend({ browserDiagnostics: [recordBrowserDiagnostics, { auto: true }] });\nexport { expect };\n";
            $managed[$config->browserBridge] = ['kind' => 'browser'];
        }

        if ($config->moduleEnabled('serena')) {
            $templates[$config->localMcpPath()] = ApplicationFiles::encode(['mcpServers' => $servers]);
            $managed[$config->localMcpPath()] = ['kind' => 'mcp_json', 'server_name' => $serverName];
        }

        $templates[$config->gitignorePath()] = "/mcp.json\n/mate-vendor-link.json\n/mate-vendor-link.id\n";
        $templates[$config->guidePath()] = $this->guideContent($project, $config, $serverName);
        $managed[$config->guidePath()] = ['kind' => 'guide'];

        if ($config->moduleEnabled('profiler')
            && (isset($project['composer']['require']['symfony/framework-bundle']) || null !== $project['installedPackages']->match('symfony/framework-bundle'))) {
            $profiler = file_get_contents(__DIR__.'/../resources/symfony/profiler.php');
            if (false === $profiler) {
                throw new \RuntimeException('The packaged development profiler configuration is missing.');
            }
            $templates[$project['profiler']['config']] = $profiler;
        }

        $files = [];
        $notes = [];
        $detached = $this->ownership->reconnectableFiles($root, $config);
        foreach ($templates as $path => $content) {
            $proposal = $this->files->proposal($root, $path, $content);
            if ('preserve' === $proposal['action'] && isset($detached[$path])) {
                if ($proposal['sha256'] === $detached[$path]) {
                    $proposal['action'] = 'update';
                    $proposal['content'] = $content;
                } else {
                    $notes[] = 'Detached application configuration changed: '.$path.'. Reconcile the project file with the proposed integration before using it.';
                }
            }
            $files[] = $proposal;
            if ($config->localMcpPath() === $path && 'preserve' === $proposal['action'] && $proposal['sha256'] !== hash('sha256', $content)) {
                $notes[] = 'Existing '.$path.' was preserved; reconcile its application paths and saved execution permission before connecting. It may retain a previous --trust-project-code flag; remove that flag and stop any already running Serena provider if recurring execution is no longer intended.';
            }
        }

        if ($config->moduleEnabled('mago') && is_file($root.'/'.$config->magoConfig)
            && !str_contains((string) file_get_contents($root.'/'.$config->magoConfig), $prepPaths['config'])) {
            $notes[] = 'Existing '.$config->magoConfig.' was preserved. Include '.$prepPaths['config'].' in its extends chain to enable Symfony wiring.';
        }

        if ('none' !== $client) {
            [$targetFile, $targetFormat] = $this->resolveMcpTarget($client, $mcpFileOverride, $mcpFormatOverride);
            if ('json' === $targetFormat) {
                $files[] = $this->planJsonMcp($root, $targetFile, $servers, $notes);
                $managed[$targetFile] = ['kind' => 'mcp_json', 'server_name' => $serverName];
            } else {
                $files[] = $this->planTomlMcp($root, $targetFile, $servers, $bindingRoot, $notes);
                $managed[$targetFile] = ['kind' => 'mcp_toml', 'server_name' => $serverName];
            }
        }

        $files = $this->ownership->record($root, $config, $files, $servers, $managed);

        return compact('files', 'notes', 'servers', 'binding');
    }

    /** @return array{string, string} */
    private function resolveMcpTarget(string $client, string $mcpFile, string $mcpFormat): array
    {
        if ('claude' === $client) {
            $file = '' !== $mcpFile ? ProjectPath::relative($mcpFile) : '.mcp.json';
            $format = '' !== $mcpFormat ? $mcpFormat : 'json';
        } elseif ('codex' === $client) {
            $file = '' !== $mcpFile ? ProjectPath::relative($mcpFile) : '.codex/config.toml';
            $format = '' !== $mcpFormat ? $mcpFormat : 'toml';
        } else {
            if ('' === $mcpFile) {
                throw new \InvalidArgumentException('Client custom requires --mcp-file with a project-relative target path.');
            }
            $file = ProjectPath::relative($mcpFile);
            $format = '' !== $mcpFormat ? $mcpFormat : (str_ends_with($file, '.toml') ? 'toml' : 'json');
        }
        if (!in_array($format, ['json', 'toml'], true)) {
            throw new \InvalidArgumentException('Choose --mcp-format json or toml.');
        }

        return [$file, $format];
    }

    private function planJsonMcp(string $root, string $relative, array $servers, array &$notes): array
    {
        $path = $this->files->path($root, $relative);
        if (!is_file($path)) {
            return $this->files->proposal($root, $relative, ApplicationFiles::encode(['mcpServers' => $servers]));
        }
        $json = $this->files->readJson($path);
        $existing = json_decode($json, flags: JSON_THROW_ON_ERROR);
        if (!$existing instanceof \stdClass || (property_exists($existing, 'mcpServers') && !$existing->mcpServers instanceof \stdClass)) {
            throw new \InvalidArgumentException('The existing '.$relative.' and its mcpServers member must be objects.');
        }
        $rootOffset = strspn($json, " \t\r\n");
        $map = JsonObjectMembers::span($json, 'mcpServers', $rootOffset);
        $target = $map[1] ?? $rootOffset;
        $additions = [];
        foreach ($servers as $name => $server) {
            $member = null === $map ? null : JsonObjectMembers::span($json, $name, $target);
            if (null === $member) {
                $additions[$name] = $server;
            } elseif (!$existing->mcpServers->$name instanceof \stdClass || (array) $existing->mcpServers->$name !== $server) {
                $notes[] = 'Existing MCP server '.$name.' in '.$relative.' was preserved; reconcile its application paths and saved execution permission before connecting. It may retain a previous --trust-project-code flag; remove that flag and stop any already running Serena provider if recurring execution is no longer intended.';
            }
        }
        if ([] === $additions) {
            return $this->files->proposal($root, $relative, '');
        }
        $entries = rtrim(ApplicationFiles::encode(null === $map ? ['mcpServers' => $additions] : $additions));
        $members = rtrim(substr($entries, 1, -1));
        $object = null === $map ? $existing : $existing->mcpServers;
        $content = substr_replace($json, $members.([] === (array) $object ? "\n" : ','), $target + 1, 0);

        return ['path' => $relative, 'action' => 'update', 'sha256' => hash('sha256', $json), 'content' => $content];
    }

    private function planTomlMcp(string $root, string $relative, array $servers, string $bindingRoot, array &$notes): array
    {
        $path = $this->files->path($root, $relative);
        if (file_exists($path) && (!is_file($path) || !is_readable($path) || filesize($path) > 1024 * 1024)) {
            throw new \InvalidArgumentException('Expected a readable '.$relative.' under 1 MiB.');
        }
        $existing = is_file($path) ? (string) file_get_contents($path) : '';
        $updated = $existing;
        foreach ($servers as $name => $server) {
            $section = "\n[mcp_servers.".$name."]\ncommand = ".json_encode($server['command'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                ."\nargs = ".json_encode($server['args'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                ."\ncwd = ".json_encode($bindingRoot, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
            if (str_contains($existing, ltrim($section, "\n"))) {
                continue;
            }
            $ambiguous = str_contains($existing, $name);
            foreach (explode("\n", $existing) as $line) {
                if (str_contains($line, 'mcp_servers')
                    && !preg_match('/^\s*\[mcp_servers\.[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*\]\s*(?:#.*)?$/', $line)) {
                    $ambiguous = true;
                }
            }
            if ($ambiguous) {
                $notes[] = 'Existing TOML MCP definitions in '.$relative.' were preserved. Reconcile the Serena application paths and saved execution permission for '.$name.' manually before connecting. They may retain a previous --trust-project-code flag; remove that flag and stop any already running Serena provider if recurring execution is no longer intended.';
                continue;
            }
            $updated .= $section;
        }
        if (!is_file($path)) {
            return $this->files->proposal($root, $relative, $updated);
        }

        return $updated === $existing
            ? $this->files->proposal($root, $relative, '')
            : ['path' => $relative, 'action' => 'update', 'sha256' => hash_file('sha256', $path), 'content' => $updated];
    }

    private function guideContent(array $project, Config $config, string $serverName): string
    {
        return "# Application development tools (xormania/symfony-dev)\n\n"
            ."This configuration belongs to this application. Repeated setup preserves existing files.\n\n"
            ."The separate --save-project-trust option adds --trust-project-code to new Serena bindings when the plan is applied. Saving it authorizes application code on every future connection, including code checked out later at the same path. It has no commit restriction or expiry. Removing the saved flag affects subsequent launches; also stop any already running Serena provider when revoking permission. --write separately allows editing and is not generated by setup.\n\n"
            ."Without --trust-project-code before serena, the provider refuses to connect. Review the application and its Mago configuration before authorizing that launch or choosing to save permission for future connections. Existing bindings are preserved and may retain permission from earlier setup. --save-project-trust does not update them; reconcile those bindings manually, removing --trust-project-code if recurring execution is no longer intended.\n\n"
            .'- Run '.$project['bin']."/symfony-dev environment --format=json for capability status.\n"
            .'- Run '.$project['bin']."/symfony-dev prepare --trust-project-code after source, dependency or service changes to refresh Symfony wiring.\n"
            .'- Connect Serena (MCP server `'.$serverName.'`) using '.$config->localMcpPath().' or pass `--client=claude|codex|custom` to setup.'."\n"
            .'- Verify Mate from this application: '.$project['bin']."/symfony-dev mate tools:call symfony_dev_project --format=json.\n"
            .'- Visit a served URL with '.$project['bin'].'/symfony-dev-browser URL and pass the output path to '.$project['bin']."/symfony-dev browser-diagnostics.\n"
            .'- Import test and expect from '.$config->browserBridge." in Playwright tests; set PROFILER_COLLECT=1 for a diagnostic run.\n"
            ."- Configure paths, MCP server name, and enabled modules via `extra.symfony-dev` in `composer.json`.\n";
    }

    private function hostRoot(string $path): string
    {
        if (!str_starts_with($path, '/') || preg_match('/[\x00-\x1f\x7f]/', $path)) {
            throw new \InvalidArgumentException('The MCP host project root must be an absolute Linux or macOS path.');
        }
        $path = rtrim($path, '/');
        if ('' === $path || array_intersect(explode('/', substr($path, 1)), ['', '.', '..'])) {
            throw new \InvalidArgumentException('The MCP host project root must not contain empty, dot or parent segments.');
        }

        return $path;
    }

    private function result(array $project, array $plan, string $mode, array $changes): array
    {
        $dependencies = $this->dependencies($project);
        $missing = DevelopmentDependencies::missing($dependencies);
        $publicFiles = array_map(static function (array $file): array {
            unset($file['content']);

            return $file;
        }, $plan['files']);
        $next = $plan['notes'];
        if ([] !== $missing) {
            $next[] = 'Use Composer in the application PHP environment to install required development dependencies.';
        }
        $next[] = 'Run symfony-dev prepare --trust-project-code for current compiled Symfony wiring.';
        $next[] = 'Requested MCP paths target '.$plan['binding']['root'].' (server '.$plan['binding']['server_name'].'); preserved bindings may differ. Configuration is not connection evidence. Supply --host-project-root when application PHP and the MCP host use different paths.';
        $next[] = $plan['binding']['requested_saved_project_trust']
            ? 'This setup request explicitly uses --save-project-trust to include --trust-project-code in new Serena bindings. New bindings written with this option authorize project code on every future connection, including later code at the selected path; there is no commit restriction or expiry. File editing separately requires --write, which setup does not add.'
            : 'This setup request does not save execution permission in new Serena bindings, when writing configuration. Review the application before authorizing a provider launch; use the separate --save-project-trust choice only when recurring execution on future connections is intended. Without launch authorization, Serena refuses to connect.';
        $next[] = 'Existing MCP bindings are preserved and may retain --trust-project-code, which authorizes application code on future connections. --save-project-trust does not update preserved bindings; reconcile them manually. Omitting it does not revoke existing permission. To revoke permission, remove the saved flag and stop any already running Serena provider; configuration changes affect subsequent launches.';

        return [
            'status' => [] !== $plan['notes'] ? 'incomplete' : 'completed',
            'summary' => 'plan' === $mode
                ? 'Development setup planned; no files or processes changed.'
                : 'Development configuration applied; inspect capability readiness before starting work.',
            'mode' => $mode,
            'root' => $project['root'],
            'php_binary' => PHP_BINARY,
            'config' => $project['config']->toArray(),
            'files' => $publicFiles,
            'dependencies' => $dependencies,
            'mcp_binding' => $plan['binding'],
            'changes' => $changes,
            'executions' => [],
            'next_steps' => $next,
        ];
    }
}
