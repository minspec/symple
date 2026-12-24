<?php

declare(strict_types=1);

namespace Minspec\Symple;

use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\Preparation\ProjectPath;

/**
 * Per-application configuration loaded from composer.json extra.symple.
 * Allows customizing every path, MCP server key, enabled module, and auto-setup policy
 * to prevent namespace and filesystem collisions across projects and toolchains.
 */
final readonly class Config
{
    public const DEFAULT_STATE_DIR = PreparationSnapshot::DEFAULT_STATE_DIR;
    public const DEFAULT_SERVER_NAME = 'symple-mago';
    public const DEFAULT_MAGO_CONFIG = PreparationSnapshot::DEFAULT_MAGO_CONFIG;
    public const DEFAULT_PROFILER_STEM = 'packages/dev/symple';
    public const DEFAULT_BROWSER_OUTPUT = 'var/symple/browser-diagnostics.json';
    public const DEFAULT_AUTO_SETUP = true;
    public const DEFAULT_ALLOW_REGEX_SEARCH = false;
    public const ALL_MODULES = ['mago', 'serena', 'browser', 'profiler', 'debug', 'maker', 'monolog'];

    /**
     * @param array<string, bool> $modules
     * @param list<class-string> $extensions
     * @param list<string> $disabledAdapters
     */
    public function __construct(
        public string $stateDir = self::DEFAULT_STATE_DIR,
        public string $serverName = self::DEFAULT_SERVER_NAME,
        public string $magoConfig = self::DEFAULT_MAGO_CONFIG,
        public string $profilerStem = self::DEFAULT_PROFILER_STEM,
        public string $browserBridge = self::DEFAULT_STATE_DIR.'/browser.mjs',
        public string $browserOutput = self::DEFAULT_BROWSER_OUTPUT,
        public bool $autoSetup = self::DEFAULT_AUTO_SETUP,
        public array $modules = [
            'mago' => true,
            'serena' => true,
            'browser' => true,
            'profiler' => true,
            'debug' => true,
            'maker' => true,
            'monolog' => true,
        ],
        public bool $allowRegexSearch = self::DEFAULT_ALLOW_REGEX_SEARCH,
        public array $extensions = [],
        public array $disabledAdapters = [],
    ) {
        self::assertServerName($this->serverName);
    }

    public static function fromComposer(array $composer): self
    {
        $raw = $composer['extra']['symple'] ?? [];
        if (!is_array($raw)) {
            throw new \InvalidArgumentException('composer.json extra.symple must be an object.');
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

        $autoSetup = self::DEFAULT_AUTO_SETUP;
        if (array_key_exists('auto-setup', $raw)) {
            if (!is_bool($raw['auto-setup'])) {
                throw new \InvalidArgumentException('extra.symple.auto-setup must be a boolean.');
            }
            $autoSetup = $raw['auto-setup'];
        }

        $modules = array_fill_keys(self::ALL_MODULES, true);
        if (array_key_exists('modules', $raw)) {
            if (!is_array($raw['modules'])) {
                throw new \InvalidArgumentException('extra.symple.modules must be an object mapping module names to booleans.');
            }
            foreach ($raw['modules'] as $name => $enabled) {
                if (!is_string($name) || !array_key_exists($name, $modules) || !is_bool($enabled)) {
                    throw new \InvalidArgumentException('Unknown or non-boolean module in extra.symple.modules: '.(string) $name);
                }
                $modules[$name] = $enabled;
            }
        }

        $allowRegexSearch = self::DEFAULT_ALLOW_REGEX_SEARCH;
        if (array_key_exists('allow-regex-search', $raw)) {
            if (!is_bool($raw['allow-regex-search'])) {
                throw new \InvalidArgumentException('extra.symple.allow-regex-search must be a boolean.');
            }
            $allowRegexSearch = $raw['allow-regex-search'];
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
            allowRegexSearch: $allowRegexSearch,
            extensions: self::names($raw, 'extensions'),
            disabledAdapters: self::names($raw, 'disabled-adapters'),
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
            'allow_regex_search' => $this->allowRegexSearch,
            'modules' => $this->modules,
            'extensions' => $this->extensions,
            'disabled_adapters' => $this->disabledAdapters,
        ];
    }

    public static function assertServerName(string $name): void
    {
        if (1 !== preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/D', $name)) {
            throw new \InvalidArgumentException('MCP server name must match [A-Za-z0-9][A-Za-z0-9_-]{0,63}.');
        }
    }

    /** @return list<string> */
    private static function names(array $raw, string $key): array
    {
        $names = array_key_exists($key, $raw) ? $raw[$key] : [];
        if (!is_array($names) || !array_is_list($names)) {
            throw new \InvalidArgumentException("extra.symple.$key must be a list.");
        }
        $seen = [];
        foreach ($names as $name) {
            if (!is_string($name) || '' === $name || trim($name) !== $name || isset($seen[$name])) {
                throw new \InvalidArgumentException("extra.symple.$key requires distinct, non-empty names.");
            }
            if ('extensions' === $key) {
                foreach (explode('\\', $name) as $part) {
                    if ('' === $part || !ctype_alpha($part[0]) && '_' !== $part[0] || !ctype_alnum(str_replace('_', 'a', $part))) {
                        throw new \InvalidArgumentException('Use fully qualified Composer class names in extra.symple.extensions.');
                    }
                }
            }
            $seen[$name] = true;
        }

        return $names;
    }

    private static function relativeOption(mixed $value, string $key): string
    {
        if (!is_string($value) || '' === trim($value)) {
            throw new \InvalidArgumentException(sprintf('extra.symple.%s must be a non-empty relative path string.', $key));
        }

        return ProjectPath::relative($value);
    }

    private static function serverNameOption(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException('extra.symple.server-name must be a string.');
        }
        self::assertServerName($value);

        return $value;
    }
}
