<?php

declare(strict_types=1);

namespace Minspec\Symple;

use Minspec\Symple\Composer\MateVendorLink;
use Minspec\Symple\Preparation\PreparationSnapshot;

/**
 * Records setup-owned writes so detachment cleanly removes managed integrations
 * without overwriting application-owned customizations or sibling MCP servers.
 */
final class SetupOwnership
{
    private const NATIVE_BROWSER = "export { test, expect } from '@playwright/test';\n";

    public function __construct(private readonly ApplicationFiles $files)
    {
    }

    /**
     * @param array<string, array{kind: string, server_name?: string}> $managed
     */
    public function record(string $root, Config $config, array $proposals, array $servers, array $managed): array
    {
        [$owned, $detached, $meta] = $this->readReceipt($root, $config);
        $previous = $owned;
        foreach ($proposals as $file) {
            $path = $file['path'];
            if ('preserve' === $file['action'] || !isset($managed[$path])) {
                continue;
            }
            $info = $managed[$path];
            $content = $file['content'];
            if ('mcp_json' === $info['kind']) {
                $serverName = $info['server_name'];
                $content = ApplicationFiles::encode($servers[$serverName]);
            } elseif ('mcp_toml' === $info['kind']) {
                $serverName = $info['server_name'];
                $content = $this->tomlTable($content, $serverName);
                if (null === $content) {
                    throw new \RuntimeException('Cannot identify the proposed TOML server table for '.$serverName.'.');
                }
            }
            $owned[$path] = hash('sha256', $content);
            $meta[$path] = $info;
            unset($detached[$path]);
        }
        if ($owned !== $previous) {
            $receiptPath = $config->receiptPath();
            $content = $this->receiptContent($owned, $detached, $meta);
            $receipt = $this->files->proposal($root, $receiptPath, $content);
            if ('preserve' === $receipt['action']) {
                $receipt['action'] = 'update';
                $receipt['content'] = $content;
            }
            $proposals[] = $receipt;
        }

        return $proposals;
    }

    public function recordPreparedConfiguration(string $root, Config $config, string $content): void
    {
        $lock = ApplicationFiles::lockProject($root);
        $magoConfigPath = $config->preparationPaths()['config'];
        [$owned, $detached, $meta] = $this->readReceipt($root, $config);
        if (isset($detached[$magoConfigPath])) {
            throw new \RuntimeException('Run setup to reconnect the detached Mago configuration before preparing.');
        }
        if (!isset($owned[$magoConfigPath])) {
            return;
        }
        $owned[$magoConfigPath] = hash('sha256', $content);
        $receipt = $this->files->proposal($root, $config->receiptPath(), '');
        $receipt['action'] = 'update';
        $receipt['content'] = $this->receiptContent($owned, $detached, $meta);
        $result = $this->files->apply($root, [$receipt]);
        if (null !== $result['error']) {
            throw new \RuntimeException($result['error']);
        }
    }

    public function detach(string $root, Config $config, bool $apply): array
    {
        $lock = $apply ? ApplicationFiles::lockProject($root) : null;
        [$owned, $detached, $meta] = $this->readReceipt($root, $config);
        $prepPaths = $config->preparationPaths();
        $inherit = 'extends = "'.$prepPaths['config'].'"';

        $candidates = $meta;
        foreach ([
            $config->magoConfig => ['kind' => 'mago'],
            $config->browserBridge => ['kind' => 'browser'],
            $config->localMcpPath() => ['kind' => 'mcp_json', 'server_name' => $config->serverName],
            '.mcp.json' => ['kind' => 'mcp_json', 'server_name' => $config->serverName],
            '.codex/config.toml' => ['kind' => 'mcp_toml', 'server_name' => $config->serverName],
            $prepPaths['config'] => ['kind' => 'mago_config'],
            $prepPaths['worker'] => ['kind' => 'worker'],
            $config->guidePath() => ['kind' => 'guide'],
        ] as $path => $defaultInfo) {
            $candidates[$path] ??= $defaultInfo;
        }

        $proposals = [];
        $review = [];
        foreach ($candidates as $path => $info) {
            $absolute = $this->files->path($root, $path);
            if (!file_exists($absolute)) {
                continue;
            }
            if (!is_file($absolute) || !is_readable($absolute) || filesize($absolute) > 1024 * 1024) {
                throw new \InvalidArgumentException('Inspect the expected regular configuration file under 1 MiB: '.$path);
            }
            $content = file_get_contents($absolute);
            if (false === $content) {
                throw new \RuntimeException('Cannot read '.$path);
            }
            $digest = hash('sha256', $content);
            $recorded = $owned[$path] ?? null;
            $next = $content;
            $kind = $info['kind'];

            if ('mcp_json' === $kind) {
                $next = $this->detachJson($content, $recorded, $path, $info['server_name'], $review);
            } elseif ('mcp_toml' === $kind) {
                $next = $this->detachToml($content, $recorded, $path, $info['server_name'], $review);
            } elseif ('mago' === $kind && str_contains($content, $prepPaths['directory'])) {
                if ($digest === $recorded && str_contains($content, $inherit."\n")) {
                    $next = str_replace($inherit."\n", '', $content);
                } else {
                    $review[$path] = 'Remove symple from Mago’s extends chain while keeping application configuration.';
                }
            } elseif ('browser' === $kind && str_contains($content, 'minspec/symple')) {
                if ($digest === $recorded) {
                    $next = self::NATIVE_BROWSER;
                } else {
                    $review[$path] = 'Replace the symple recorder import with the application’s Playwright fixtures.';
                }
            } elseif ('mago_config' === $kind) {
                $native = PreparationSnapshot::NATIVE_CONFIG;
                if (null !== $recorded && ($digest === $recorded || $native === $content)) {
                    $next = $native;
                    $detached[$path] = hash('sha256', $next);
                } elseif (str_contains($content, 'symple-wiring') || str_contains($content, 'worker.php')) {
                    $review[$path] = 'Remove the symple extension-host table and references to its worker.';
                }
            } elseif ('worker' === $kind) {
                if ($digest === $recorded) {
                    $next = null;
                } elseif (str_contains($content, 'Minspec\\Symple') || str_contains($content, 'minspec/symple')) {
                    $review[$path] = 'Retire this symple worker after disconnecting its Mago extension host.';
                }
            } elseif ('guide' === $kind && $digest === $recorded) {
                $next = null;
            }

            if (null !== $recorded && null !== $next) {
                $neutral = match ($kind) {
                    'browser' => self::NATIVE_BROWSER === $next,
                    'mcp_json' => $path === $config->localMcpPath() && $this->emptyLocalBinding($next),
                    'mago' => hash('sha256', str_replace("\n\n[source]", "\n".$inherit."\n\n[source]", $next)) === $recorded,
                    default => false,
                };
                if ($neutral) {
                    $detached[$path] = hash('sha256', $next);
                }
            }
            if ($next !== $content) {
                $proposals[] = ['path' => $path, 'action' => null === $next ? 'remove' : 'update', 'sha256' => $digest, 'content' => $next];
            }
        }

        $receiptPath = $config->receiptPath();
        $receipt = $this->files->path($root, $receiptPath);
        if ($owned) {
            $proposals[] = [
                'path' => $receiptPath,
                'action' => $detached ? 'update' : 'remove',
                'sha256' => hash_file('sha256', $receipt),
                'content' => $this->receiptContent([], $detached, $meta),
            ];
        }

        $steps = ['Stop running symple providers. Replace direct package imports or custom MCP bindings with native equivalents.'];
        foreach ($review as $path => $message) {
            $steps[] = $path.': '.$message;
        }
        $mate = MateVendorLink::detachment($root, $config->stateDir, false);
        if (null !== $mate['note']) {
            $steps[] = $mate['note'];
        }
        $changes = [];
        $status = [] === $review ? 'completed' : 'incomplete';
        $summary = $review ? 'Application-owned integrations require manual reconciliation before removal.' : 'Detachment plan ready.';
        if ($apply && !$review) {
            if ($proposals && is_dir($this->files->path($root, $prepPaths['directory']))) {
                $lockPath = $this->files->path($root, $prepPaths['lock']);
                $prepareLock = fopen($lockPath, file_exists($lockPath) ? 'rb' : 'x+b');
                if (false === $prepareLock || !flock($prepareLock, LOCK_EX | LOCK_NB)) {
                    throw new \RuntimeException('Symfony preparation is running. Retry detachment after it completes.');
                }
            }
            $result = $this->files->apply($root, $proposals);
            $changes = $result['changes'];
            if (null === $result['error']) {
                $changes = array_merge($changes, MateVendorLink::detachment($root, $config->stateDir, true)['files']);
            }
            $status = null === $result['error'] ? 'completed' : 'failed';
            $summary = $result['error'] ?? 'Managed integrations detached.';
        }
        $steps[] = 'completed' === $status && $apply
            ? 'Run composer remove --dev minspec/symple and verify the application’s development tools.'
            : 'Review the plan, reconcile any listed application-owned integration, then run symple detach --apply before Composer removal.';

        return [
            'status' => $status,
            'summary' => $summary,
            'root' => $root,
            'mode' => $apply ? 'apply' : 'plan',
            'files' => array_map(static fn (array $file): array => ['path' => $file['path'], 'action' => $file['action']], array_merge($proposals, $mate['files'])),
            'review' => array_keys($review),
            'changes' => $changes,
            'next_steps' => $steps,
        ];
    }

    public function hasRecordedSetup(string $root, Config $config): bool
    {
        [$owned, $detached] = $this->readReceipt($root, $config);

        return [] !== $owned || [] !== $detached;
    }

    public function reconnectableFiles(string $root, Config $config): array
    {
        return $this->readReceipt($root, $config)[1];
    }

    public function verifyClientConfiguration(string $root, Config $config, string $kind, ?string $expectedLauncher = null): ?bool
    {
        $relative = 'browser' === $kind ? $config->browserBridge : $config->localMcpPath();
        try {
            $path = $this->files->path($root, $relative);
            if (!is_file($path) || !is_readable($path) || filesize($path) > 1024 * 1024) {
                return null;
            }
            [$owned, , $meta] = $this->readReceipt($root, $config);
            $recorded = $owned[$relative] ?? null;
            if ('browser' === $kind) {
                $digest = hash_file('sha256', $path);
                if (hash('sha256', self::NATIVE_BROWSER) === $digest) {
                    return false;
                }

                return $recorded === $digest ? true : null;
            }
            $json = $this->files->readJson($path);
            $decoded = json_decode($json, flags: JSON_THROW_ON_ERROR);
            if (!$decoded instanceof \stdClass) {
                return null;
            }
            $serverName = $meta[$relative]['server_name'] ?? $config->serverName;
            $map = JsonObjectMembers::span($json, 'mcpServers', strspn($json, " \t\r\n"));
            if (null === $map || ($decoded->mcpServers instanceof \stdClass && [] === (array) $decoded->mcpServers)) {
                return false;
            }
            if ($decoded->mcpServers instanceof \stdClass && null !== JsonObjectMembers::span($json, $serverName, $map[1])) {
                $server = $decoded->mcpServers->$serverName;
                if ($server instanceof \stdClass && self::serverDigest($server) === $recorded) {
                    return null === $expectedLauncher || (($server->command ?? null) === $expectedLauncher
                        && is_array($server->args ?? null) && ['--project-root', $root] === array_slice($server->args, 0, 2));
                }
            }
        } catch (\JsonException|\InvalidArgumentException) {
        }

        return null;
    }

    private static function serverDigest(\stdClass $server): string
    {
        return hash('sha256', ApplicationFiles::encode((array) $server));
    }

    private function emptyLocalBinding(string $source): bool
    {
        $data = json_decode($source, true, 512, JSON_THROW_ON_ERROR);

        return ['mcpServers' => []] === $data;
    }

    private function receiptContent(array $owned, array $detached, array $meta): string
    {
        return ApplicationFiles::encode(['schema' => 2, 'integrations' => $owned, 'detached' => $detached, 'meta' => $meta]);
    }

    private function readReceipt(string $root, Config $config): array
    {
        $path = $this->files->path($root, $config->receiptPath());
        if (!file_exists($path)) {
            return [[], [], []];
        }
        $data = $this->files->json($path);
        if (2 !== ($data['schema'] ?? null)
            || !is_array($data['integrations'] ?? null)
            || !is_array($data['detached'] ?? null)
            || !is_array($data['meta'] ?? null)
            || array_intersect_key($data['integrations'], $data['detached'])) {
            throw new \InvalidArgumentException('Unrecognized setup ownership record: '.$config->receiptPath());
        }
        foreach ($data['integrations'] + $data['detached'] as $name => $digest) {
            if (!isset($data['meta'][$name]) || !is_string($digest) || 64 !== strlen($digest) || 64 !== strspn($digest, '0123456789abcdef')) {
                throw new \InvalidArgumentException('Invalid integration in '.$config->receiptPath());
            }
        }
        foreach ($data['meta'] as $name => $info) {
            $kind = $info['kind'] ?? null;
            if (!is_string($name) || !in_array($kind, ['mago', 'mago_config', 'worker', 'browser', 'guide', 'mcp_json', 'mcp_toml'], true)
                || (in_array($kind, ['mcp_json', 'mcp_toml'], true) && (!is_string($info['server_name'] ?? null) || '' === $info['server_name']))) {
                throw new \InvalidArgumentException('Invalid integration metadata in '.$config->receiptPath());
            }
        }

        return [$data['integrations'], $data['detached'], $data['meta']];
    }

    private function detachJson(string $content, ?string $recorded, string $path, string $serverName, array &$review): string
    {
        $decoded = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        if (!$decoded instanceof \stdClass || (property_exists($decoded, 'mcpServers') && !$decoded->mcpServers instanceof \stdClass)) {
            throw new \InvalidArgumentException('Expected an MCP client configuration object in '.$path);
        }
        $map = JsonObjectMembers::span($content, 'mcpServers', strspn($content, " \t\r\n"));
        if (null === $map) {
            return $content;
        }
        $member = JsonObjectMembers::span($content, $serverName, $map[1]);
        $next = $content;
        foreach ($decoded->mcpServers as $name => $server) {
            if ($serverName === $name && null !== $member) {
                if ($server instanceof \stdClass && self::serverDigest($server) === $recorded) {
                    [$start, , $end] = $member;
                    $separator = $end + strspn($content, " \t\r\n", $end);
                    if (',' === $content[$separator]) {
                        $end = $separator + 1;
                    } else {
                        $preceding = strlen(rtrim(substr($content, 0, $start)));
                        if (',' === $content[$preceding - 1]) {
                            $start = $preceding - 1;
                        }
                    }
                    $next = substr_replace($content, '', $start, $end - $start);
                    continue;
                }
            }
            if ($server instanceof \stdClass && $this->usesLauncher($server)) {
                $review[$path] = 'Server '.$name.' still launches symple-mago. Replace or remove that server before removing the package.';
            }
        }

        return $next;
    }

    private function usesLauncher(\stdClass $server): bool
    {
        $command = $server->command ?? '';
        if (is_string($command) && 'symple-mago' === basename(str_replace('\\', '/', $command))) {
            return true;
        }
        foreach ((array) ($server->args ?? []) as $argument) {
            if (is_string($argument) && preg_match('~(?:^|[/\\\\\s])symple-mago(?:$|\s)~', $argument)) {
                return true;
            }
        }

        return false;
    }

    private function tomlTable(string $content, string $serverName): ?string
    {
        $quoted = preg_quote($serverName, '~');
        $pattern = '~^\[mcp_servers\.'.$quoted.'\]\ncommand = [^\n]*\nargs = [^\n]*\ncwd = [^\n]*\n~m';

        return 1 === preg_match_all($pattern, $content, $matches) ? $matches[0][0] : null;
    }

    private function detachToml(string $content, ?string $recorded, string $path, string $serverName, array &$review): string
    {
        if (!str_contains($content, $serverName)) {
            return $content;
        }
        $table = $this->tomlTable($content, $serverName);
        if (null !== $table && hash('sha256', $table) === $recorded
            && !str_contains($content, '"""') && !str_contains($content, "'''")) {
            [$before, $after] = explode($table, $content, 2);
            if (preg_match('~\A(?:\h*(?:\#[^\n]*)?\n)*\h*(?:\[|\z)~', $after)
                && !str_contains($before.$after, $serverName)) {
                return $before.$after;
            }
        }
        $review[$path] = 'Review and remove or replace the customized '.$serverName.' server table, including its nested settings.';

        return $content;
    }
}
