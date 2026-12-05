<?php

declare(strict_types=1);

namespace Xormania\SymfonyDev;

use Xormania\SymfonyDev\Preparation\PreparationSnapshot;
use Xormania\SymfonyDev\Preparation\ProjectPath;

/**
 * Per-application configuration loaded from composer.json extra.symfony-dev.
 * Allows customizing every path, MCP server key, enabled module, and auto-setup policy
 * to prevent namespace and filesystem collisions across projects and toolchains.
 */
final readonly class Config
{
    public const DEFAULT_STATE_DIR = PreparationSnapshot::DEFAULT_STATE_DIR;
    public const DEFAULT_SERVER_NAME = 'symfony-dev-mago';
    public const DEFAULT_MAGO_CONFIG = PreparationSnapshot::DEFAULT_MAGO_CONFIG;
    public const DEFAULT_PROFILER_STEM = 'packages/dev/symfony_dev';
    public const DEFAULT_BROWSER_OUTPUT = 'var/symfony-dev/browser-diagnostics.json';
    public const ALL_MODULES = ['mago', 'serena', 'browser', 'profiler', 'debug', 'maker', 'monolog'];

    /** @param array<string, bool> $modules */
    public function __construct(
        public string $stateDir = self::DEFAULT_STATE_DIR,
        public string $serverName = self::DEFAULT_SERVER_NAME,
        public string $magoConfig = self::DEFAULT_MAGO_CONFIG,
        public string $profilerStem = self::DEFAULT_PROFILER_STEM,
        public string $browserBridge = self::DEFAULT_STATE_DIR.'/browser.mjs',
        public string $browserOutput = self::DEFAULT_BROWSER_OUTPUT,
        public bool $autoSetup = false,
        public array $modules = [
            'mago' => true,
            'serena' => true,
            'browser' => true,
            'profiler' => true,
            'debug' => true,
            'maker' => true,
            'monolog' => true,
        ],
    ) {
        self::assertServerName($this->serverName);
    }

    public static function fromComposer(array $composer): self
    {
        $raw = $composer['extra']['symfony-dev'] ?? [];
        if (!is_array($raw)) {
            throw new \InvalidArgumentException('composer.json extra.symfony-dev must be an object.');
        }

        $stateDir = isset($raw['state-dir'])
            ? self::relativeOption($raw['state-dir'], 'state-dir')
            : self::DEFAULT_STATE_DIR;
        $serverName = isset($raw['server-name'])
            ? self::serverNameOption($raw['server-name'])
            : self::DEFAULT_SERVER_NAME;
        $magoConfig = isset($raw['mago-config'])
            ? self::relativeOption($raw['mago-config'], 'mago-config')
            : self::DEFAULT_MAGO_CONFIG;
        $profilerStem = isset($raw['profiler-config'])
            ? self::relativeOption($raw['profiler-config'], 'profiler-config')
            : self::DEFAULT_PROFILER_STEM;
        $browserBridge = isset($raw['browser-bridge'])
            ? self::relativeOption($raw['browser-bridge'], 'browser-bridge')
            : $stateDir.'/browser.mjs';
        $browserOutput = isset($raw['browser-output'])
            ? self::relativeOption($raw['browser-output'], 'browser-output')
            : self::DEFAULT_BROWSER_OUTPUT;

        $autoSetup = false;
        if (array_key_exists('auto-setup', $raw)) {
            if (!is_bool($raw['auto-setup'])) {
                throw new \InvalidArgumentException('extra.symfony-dev.auto-setup must be a boolean.');
            }
            $autoSetup = $raw['auto-setup'];
        }

        $modules = array_fill_keys(self::ALL_MODULES, true);
        if (array_key_exists('modules', $raw)) {
            if (!is_array($raw['modules'])) {
                throw new \InvalidArgumentException('extra.symfony-dev.modules must be an object mapping module names to booleans.');
            }
            foreach ($raw['modules'] as $name => $enabled) {
                if (!is_string($name) || !array_key_exists($name, $modules) || !is_bool($enabled)) {
                    throw new \InvalidArgumentException('Unknown or non-boolean module in extra.symfony-dev.modules: '.(string) $name);
                }
                $modules[$name] = $enabled;
            }
        }

        return new self(
            stateDir: $stateDir,
            serverName: $serverName,
            magoConfig: $magoConfig,
            profilerStem: $profilerStem,
            browserBridge: $browserBridge,
            browserOutput: $browserOutput,
            autoSetup: $autoSetup,
            modules: $modules,
        );
    }

    public function moduleEnabled(string $name): bool
    {
        return $this->modules[$name] ?? false;
    }

    public function localMcpPath(): string
    {
        return $this->stateDir.'/mcp.json';
    }

    public function guidePath(): string
    {
        return $this->stateDir.'/README.md';
    }

    public function receiptPath(): string
    {
        return $this->stateDir.'/setup-ownership.json';
    }

    public function gitignorePath(): string
    {
        return $this->stateDir.'/.gitignore';
    }

    /** @return array{state_dir: string, directory: string, config: string, worker: string, reference: string, manifest: string, lock: string} */
    public function preparationPaths(): array
    {
        return PreparationSnapshot::pathsFor($this->stateDir);
    }

    public function toArray(): array
    {
        return [
            'state_dir' => $this->stateDir,
            'server_name' => $this->serverName,
            'mago_config' => $this->magoConfig,
            'profiler_config' => $this->profilerStem,
            'browser_bridge' => $this->browserBridge,
            'browser_output' => $this->browserOutput,
            'auto_setup' => $this->autoSetup,
            'modules' => $this->modules,
        ];
    }

    public static function assertServerName(string $name): void
    {
        if (1 !== preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/D', $name)) {
            throw new \InvalidArgumentException('MCP server name must match [A-Za-z0-9][A-Za-z0-9_-]{0,63}.');
        }
    }

    private static function relativeOption(mixed $value, string $key): string
    {
        if (!is_string($value) || '' === trim($value)) {
            throw new \InvalidArgumentException(sprintf('extra.symfony-dev.%s must be a non-empty relative path string.', $key));
        }

        return ProjectPath::relative($value);
    }

    private static function serverNameOption(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException('extra.symfony-dev.server-name must be a string.');
        }
        self::assertServerName($value);

        return $value;
    }
}
