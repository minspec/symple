<?php

declare(strict_types=1);

namespace Minspec\Symple\Preparation;

/**
 * Dependency-free schema shared by minspec/symple and the standalone Serena provider image.
 * Honors extra.symple.state-dir and extra.symple.mago-config from composer.json.
 */
final class PreparationSnapshot
{
    public const DEFAULT_STATE_DIR = '.symple';
    public const DEFAULT_MAGO_CONFIG = 'mago.toml';
    public const REQUIREMENTS = [
        'carthage-software/mago' => '1.61.0',
        'byte-kitsune/mago-symfony-wiring' => '1.3.2',
    ];

    public const MAX_OUTPUT_BYTES = 64 * 1024 * 1024;
    private const MAX_INPUT_BYTES = 256 * 1024 * 1024;
    private const MAX_INPUT_FILES = 20000;
    public const NATIVE_CONFIG = "# symple PHP tools. Run symple prepare to enable compiled Symfony wiring.\n";

    public static function pathsFor(string $stateDir = self::DEFAULT_STATE_DIR): array
    {
        $stateDir = ProjectPath::relative($stateDir);
        $directory = $stateDir.'/mago';

        return [
            'state_dir' => $stateDir,
            'directory' => $directory,
            'config' => $directory.'/config.toml',
            'worker' => $directory.'/worker.php',
            'reference' => $directory.'/container-reference.dev.json',
            'graph' => $directory.'/symfony-graph.dev.json',
            'evolution' => $directory.'/evolution-ledger.jsonl',
            'invariants' => $directory.'/invariants.json',
            'manifest' => $directory.'/preparation.json',
            'lock' => $directory.'/.prepare.lock',
        ];
    }

    public static function activeConfig(string $stateDir = self::DEFAULT_STATE_DIR): string
    {
        $worker = self::pathsFor($stateDir)['worker'];

        return "# symple compiled Symfony wiring. Refresh with symple prepare after application changes.\n"
            ."# Extend this file from the application's root Mago configuration.\n"
            ."[extension-hosts.symple-wiring]\n"
            .'command = ["php", "-d", "display_errors=stderr", "-d", "memory_limit=1G", '.json_encode($worker, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."]\n"
            ."working-directory = \".\"\n"
            ."workers = 1\n"
            ."request-timeout-ms = 30000\n"
            ."shutdown-timeout-ms = 2000\n"
            ."environment = { MAGO_EXTENSION_BACKEND = \"php\" }\n";
    }

    /** @return array{state_dir: string, mago_config: string} */
    public function layout(string $root): array
    {
        $composerPath = $root.'/composer.json';
        if (!file_exists($composerPath) && !is_link($composerPath)) {
            return ['state_dir' => self::DEFAULT_STATE_DIR, 'mago_config' => self::DEFAULT_MAGO_CONFIG];
        }
        $composer = $this->readJson($root, 'composer.json', 16 * 1024 * 1024);
        if ([] !== $composer && array_is_list($composer)) {
            throw new \RuntimeException('Project composer.json must contain a JSON object.');
        }
        $extra = is_array($composer['extra']['symple'] ?? null) ? $composer['extra']['symple'] : [];
        $stateDir = is_string($extra['state-dir'] ?? null) ? ProjectPath::relative($extra['state-dir']) : self::DEFAULT_STATE_DIR;
        $magoConfig = is_string($extra['mago-config'] ?? null) ? ProjectPath::relative($extra['mago-config']) : self::DEFAULT_MAGO_CONFIG;

        return ['state_dir' => $stateDir, 'mago_config' => $magoConfig];
    }

    /** Read only data, under the same publication lock used by the writer. */
    public function readiness(string $root): array
    {
        $native = [
            'state' => 'unprepared',
            'enabled' => false,
            'fresh' => false,
            'generation' => null,
            'summary' => 'Compiled Symfony wiring has not been prepared.',
        ];
        $lock = null;
        try {
            $layout = $this->layout($root);
            $paths = self::pathsFor($layout['state_dir']);
            $activeConfig = self::activeConfig($layout['state_dir']);

            $lockPath = $root.'/'.$paths['lock'];
            if (file_exists($lockPath) || is_link($lockPath)) {
                $this->readFile($root, $paths['lock'], 1024);
                $lock = fopen($lockPath, 'rb');
                if (false === $lock || !flock($lock, LOCK_SH | LOCK_NB)) {
                    return $this->refused('unavailable', 'Symfony preparation is in progress.');
                }
            }
            $configPath = $root.'/'.$paths['config'];
            if (!file_exists($configPath) && !is_link($configPath)) {
                foreach ([$paths['worker'], $paths['manifest'], $paths['reference'], $paths['graph']] as $relative) {
                    if (file_exists($root.'/'.$relative) || is_link($root.'/'.$relative)) {
                        return $this->refused('unavailable', 'Symfony preparation is incomplete.');
                    }
                }

                return $native;
            }
            $config = $this->readFile($root, $paths['config'], 65536);
            if (self::NATIVE_CONFIG === $config) {
                return $native;
            }
            if ($activeConfig !== $config) {
                return $this->refused('unavailable', 'The owned Mago configuration differs from symple configuration. Reconcile it with setup before preparing.');
            }
            $vendor = $this->vendorDirectory($root);
            $this->dependencies($root, $vendor);
            $this->checkWorker($root, $vendor, $layout['state_dir']);
            $manifestBytes = $this->readFile($root, $paths['manifest'], 1024 * 1024);
            $manifest = json_decode($manifestBytes, true, 128, JSON_THROW_ON_ERROR);
            if (!is_array($manifest)
                || ($manifest['schema'] ?? null) !== 1 || ($manifest['state'] ?? null) !== 'ready'
                || ($manifest['enabled'] ?? null) !== true || ($manifest['vendor_directory'] ?? null) !== $vendor
                || ($manifest['environment'] ?? null) !== 'dev' || !is_string($manifest['preparation_id'] ?? null)
                || !preg_match('/\A[a-f0-9]{32}\z/D', $manifest['preparation_id'])) {
                return $this->refused('stale', 'The Symfony preparation manifest is invalid or incomplete.');
            }
            foreach (['reference_sha256', 'graph_sha256', 'inputs_sha256'] as $key) {
                if (!is_string($manifest[$key] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $manifest[$key])) {
                    return $this->refused('stale', 'The Symfony preparation manifest has invalid hashes.');
                }
            }
            $referenceHash = hash('sha256', $this->readFile($root, $paths['reference'], self::MAX_OUTPUT_BYTES));
            if (!hash_equals($manifest['reference_sha256'], $referenceHash)) {
                return $this->refused('stale', 'The compiled Symfony reference is missing or has changed.');
            }
            $graphHash = hash('sha256', $this->readFile($root, $paths['graph'], self::MAX_OUTPUT_BYTES));
            if (!hash_equals($manifest['graph_sha256'], $graphHash)) {
                return $this->refused('stale', 'The compiled Symfony graph is missing or has changed.');
            }
            $snapshot = $this->snapshot($root, $vendor, null, $layout['state_dir'], $layout['mago_config']);
            if (!hash_equals($manifest['inputs_sha256'], $snapshot['sha256'])) {
                return $this->refused('stale', 'Application source, configuration or dependency metadata changed after Symfony preparation.');
            }
            if ($manifestBytes !== $this->readFile($root, $paths['manifest'], 1024 * 1024)
                || $config !== $this->readFile($root, $paths['config'], 65536)
                || !hash_equals($referenceHash, hash('sha256', $this->readFile($root, $paths['reference'], self::MAX_OUTPUT_BYTES)))
                || !hash_equals($graphHash, hash('sha256', $this->readFile($root, $paths['graph'], self::MAX_OUTPUT_BYTES)))) {
                return $this->refused('stale', 'Symfony preparation changed during verification.');
            }

            $generationMaterial = $manifestBytes."\0".$referenceHash."\0".$graphHash."\0".$snapshot['sha256'];

            return [
                'state' => 'ready',
                'enabled' => true,
                'fresh' => true,
                'preparation_id' => $manifest['preparation_id'],
                'prepared_at' => $manifest['prepared_at'] ?? null,
                'generation' => hash('sha256', $generationMaterial),
                'source_files' => $snapshot['files'],
                'summary' => 'Compiled Symfony facts match the tracked application inputs.',
            ];
        } catch (\Throwable) {
            return $this->refused('unavailable', 'Symfony preparation is unavailable or its inputs cannot be verified. Run setup, inspect dependencies, then prepare in the application’s PHP environment.');
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    private function refused(string $state, string $summary): array
    {
        return ['state' => $state, 'enabled' => true, 'fresh' => false, 'generation' => null, 'summary' => $summary];
    }

    /** @return array<string, mixed> */
    public static function decodeGraph(string $raw): array
    {
        $graph = json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($graph)
            || '1' !== ($graph['schema_version'] ?? null)
            || 'dev' !== ($graph['environment'] ?? null)
            || !is_array($graph['nodes'] ?? null) || ([] !== $graph['nodes'] && array_is_list($graph['nodes']))
            || !is_array($graph['edges'] ?? null) || !array_is_list($graph['edges'])
            || !is_array($graph['sources'] ?? null) || array_is_list($graph['sources'])
            || !is_array($graph['dynamic_edges'] ?? null) || !array_is_list($graph['dynamic_edges'])
            || !is_array($graph['incomplete_files'] ?? null) || !array_is_list($graph['incomplete_files'])
            || ($graph['graph_complete'] ?? null) !== ([] === $graph['incomplete_files'])) {
            throw new \UnexpectedValueException('Prepared Symfony semantic graph has an unsupported schema.');
        }

        return $graph;
    }

    /** Files owned by setup; callers must preserve differing application-owned contents. */
    public static function configurationFiles(string $vendorDirectory = 'vendor', string $stateDir = self::DEFAULT_STATE_DIR): array
    {
        $vendorDirectory = ProjectPath::relative($vendorDirectory);
        $paths = self::pathsFor($stateDir);
        $depth = substr_count($paths['worker'], '/') + 1;
        $worker = <<<'PHP'
<?php

declare(strict_types=1);

$root = dirname(__FILE__, __SYMPLE_DEPTH__);
require $root.'/'.__SYMPLE_VENDOR__.'/autoload.php';

$preparation = new \Minspec\Symple\SymfonyPreparation();
try {
    if (['--check'] === array_slice($argv, 1)) {
        $state = $preparation->status($root);
        echo json_encode([
            'enabled' => $state['enabled'],
            'fresh' => $state['fresh'],
            'preparationId' => $state['preparation_id'],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        if ($state['enabled'] && !$state['fresh']) {
            fwrite(STDERR, $state['summary']." Run symple prepare in the application's PHP environment, then retry.\n");
            exit(3);
        }
        exit(0);
    }
    if (count($argv) !== 1) {
        throw new \InvalidArgumentException('Use worker.php without arguments, or --check.');
    }
    $preparation->assertFresh($root);
    putenv('MAGO_EXTENSION_BACKEND=php');
    (new \Mago\Sdk\Worker(
        \ByteKitsune\MagoSymfonyWiring\SymfonyWiringExtension::fromContainerReference(
            $root,
            __SYMPLE_REFERENCE__,
        ),
    ))->run();
} catch (\Throwable) {
    fwrite(STDERR, "Symfony wiring is unavailable. Run symple environment, then symple prepare in the application's PHP environment.\n");
    exit(3);
}
PHP;
        $renderedWorker = str_replace(
            ['__SYMPLE_DEPTH__', '__SYMPLE_VENDOR__', '__SYMPLE_REFERENCE__'],
            [(string) $depth, var_export($vendorDirectory, true), var_export($paths['reference'], true)],
            $worker,
        )."\n";

        return [
            $paths['config'] => self::NATIVE_CONFIG,
            $paths['worker'] => $renderedWorker,
            $paths['directory'].'/.gitignore' => "/container-reference.dev.json\n/symfony-graph.dev.json\n/evolution-ledger.jsonl\n/preparation.json\n/.prepare.lock\n/.prepare-*/\n/.tmp-*\n/.refactor-journal-*.json\n/.refactor-journals/\n",
        ];
    }

    public function vendorDirectory(string $root): string
    {
        $composer = $this->readJson($root, 'composer.json', 16 * 1024 * 1024);
        $vendor = ProjectPath::composerDirectory($root, $composer['config']['vendor-dir'] ?? 'vendor');
        if (!is_dir($root.'/'.$vendor)) {
            throw new \RuntimeException('Install Composer dependencies in the application’s configured vendor directory.');
        }

        return $vendor;
    }

    public function dependencies(string $root, string $vendor): void
    {
        $metadata = $this->readJson($root, $vendor.'/composer/installed.json', 16 * 1024 * 1024);
        $installed = [];
        $packageList = is_array($metadata['packages'] ?? null) ? $metadata['packages'] : [];
        foreach ($packageList as $package) {
            if (is_array($package) && is_string($package['name'] ?? null)) {
                $installed[$package['name']] = ltrim((string) ($package['version'] ?? ''), 'v');
            }
        }
        foreach (self::REQUIREMENTS as $name => $version) {
            if (($installed[$name] ?? null) !== $version) {
                throw new \RuntimeException('Symfony wiring requires installed '.$name.':'.$version.'. Run Composer in the application PHP environment to restore the development toolchain declared by minspec/symple.');
            }
        }
        foreach ([
            $vendor.'/autoload.php',
            $vendor.'/byte-kitsune/mago-symfony-wiring/bin/create-container-reference.php',
            $vendor.'/carthage-software/mago/composer/src/Sdk/Worker.php',
        ] as $path) {
            $this->readFile($root, $path, 1024 * 1024);
        }
    }

    public function checkWorker(string $root, string $vendor, string $stateDir = self::DEFAULT_STATE_DIR): void
    {
        $paths = self::pathsFor($stateDir);
        if ($this->readFile($root, $paths['worker'], 65536) !== self::configurationFiles($vendor, $stateDir)[$paths['worker']]) {
            throw new \RuntimeException('The owned Symfony wiring worker is missing or differs from this package. Reconcile it with setup.');
        }
    }

    public function snapshot(
        string $root,
        string $vendor,
        ?string $configOverride = null,
        string $stateDir = self::DEFAULT_STATE_DIR,
        string $magoConfig = self::DEFAULT_MAGO_CONFIG,
    ): array {
        $paths = self::pathsFor($stateDir);
        $composer = $this->readJson($root, 'composer.json', 16 * 1024 * 1024);
        $inputs = [
            'composer.json', 'composer.lock', 'bin/console', 'config', 'src', 'templates', 'tests',
            'translations', 'assets/controllers',
            $magoConfig, $paths['config'], $paths['worker'], $vendor.'/autoload.php',
            $vendor.'/composer', $vendor.'/carthage-software/mago/composer/src',
            $vendor.'/byte-kitsune/mago-symfony-wiring/src',
            $vendor.'/byte-kitsune/mago-symfony-wiring/bin/create-container-reference.php',
        ];
        foreach (['autoload', 'autoload-dev'] as $section) {
            foreach (['psr-4', 'psr-0'] as $kind) {
                foreach (($composer[$section][$kind] ?? []) as $entries) {
                    foreach ((array) $entries as $path) {
                        if (is_string($path)) {
                            $inputs[] = ProjectPath::relative($path, allowRoot: true);
                        }
                    }
                }
            }
            foreach (['classmap', 'files'] as $kind) {
                foreach (($composer[$section][$kind] ?? []) as $path) {
                    if (is_string($path)) {
                        $inputs[] = ProjectPath::relative($path, allowRoot: true);
                    }
                }
            }
        }
        $entries = [];
        $bytes = 0;
        $seen = [];
        $stateTop = explode('/', $paths['state_dir'])[0];
        foreach (array_unique($inputs) as $path) {
            if (strpbrk($path, '*?[') !== false) {
                $matches = glob($root.'/'.$path, GLOB_NOSORT);
                if (false === $matches) {
                    throw new \RuntimeException('An application autoload path cannot be inspected.');
                }
                sort($matches, SORT_STRING);
                $entries['glob:'.$path] = array_map(static fn (string $match): string => substr($match, strlen($root) + 1), $matches);
                foreach ($matches as $match) {
                    $this->collect($root, substr($match, strlen($root) + 1), $vendor, $stateTop, $entries, $bytes, $seen);
                }
                continue;
            }
            $this->collect($root, $path, $vendor, $stateTop, $entries, $bytes, $seen);
        }
        if (null !== $configOverride) {
            $entries[$paths['config']] = hash('sha256', $configOverride);
        }
        // Track ONLY declared variable key names from root `.env` template (NEVER values or `.env.*` files).
        $entries['env_keys:.env'] = self::envTemplateKeys($root);
        ksort($entries, SORT_STRING);

        return ['sha256' => hash('sha256', self::json($entries)), 'files' => count($entries), 'bytes' => $bytes];
    }

    /**
     * Extract ONLY declared variable key names from the root `.env` template file.
     * Values, comments, `.env.local`, and all other `.env.*` files are never read or hashed.
     *
     * @return list<string>|null
     */
    public static function envTemplateKeys(string $root): ?array
    {
        $envFile = rtrim($root, '/').'/.env';
        if (!file_exists($envFile) || is_link($envFile) || !is_file($envFile) || !is_readable($envFile)) {
            return null;
        }
        $canonicalRoot = realpath($root);
        $canonicalEnv = realpath($envFile);
        if (false === $canonicalRoot || false === $canonicalEnv || $canonicalEnv !== rtrim($canonicalRoot, '/').'/.env') {
            return null;
        }
        $size = filesize($envFile);
        if (false === $size || $size > 256 * 1024) {
            return null;
        }
        $lines = file($envFile, FILE_IGNORE_NEW_LINES);
        if (!is_array($lines)) {
            return null;
        }
        $declared = [];
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if ('' === $trimmed || str_starts_with($trimmed, '#')) {
                continue;
            }
            if (str_starts_with($trimmed, 'export ')) {
                $trimmed = ltrim(substr($trimmed, 7));
            }
            $eq = strpos($trimmed, '=');
            if (false === $eq || $eq < 1) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $eq));
            if ('' !== $key && strspn($key, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_') === strlen($key)) {
                $declared[$key] = true;
            }
        }
        $keys = array_keys($declared);
        sort($keys, SORT_STRING);

        return $keys;
    }

    private function collect(string $root, string $relative, string $vendor, string $stateTop, array &$entries, int &$bytes, array &$seen): void
    {
        if (self::excludedInput($relative)) {
            return;
        }
        if (count($entries) >= self::MAX_INPUT_FILES) {
            throw new \RuntimeException('Preparation exceeds the supported 20,000 tracked input files.');
        }
        $path = $root.('' === $relative ? '' : '/'.$relative);
        if (!file_exists($path) && !is_link($path)) {
            $entries[$relative] = null;

            return;
        }
        $canonical = realpath($path);
        if (false === $canonical || ($canonical !== $root && !str_starts_with($canonical, $root.'/'))) {
            throw new \RuntimeException('An application input points outside the selected project.');
        }
        if (self::excludedInput(ltrim(substr($canonical, strlen($root)), '/'))) {
            return;
        }
        if (is_link($path)) {
            $entries['link:'.$relative] = substr($canonical, strlen($root) + 1);
        }
        if (is_dir($path)) {
            if (isset($seen[$canonical])) {
                return;
            }
            $seen[$canonical] = true;
            $entries['dir:'.$relative] = true;
            $children = scandir($path);
            if (false === $children) {
                throw new \RuntimeException('An application input directory is unreadable.');
            }
            foreach ($children as $name) {
                if ('.' === $name || '..' === $name) {
                    continue;
                }
                if ('' === $relative && in_array($name, ['.git', $stateTop, '.serena', '.agents', '.claude',
                    'var', 'node_modules', 'public', '.cache'], true)) {
                    continue;
                }
                if ($canonical.'/'.$name === $root.'/'.$vendor) {
                    continue;
                }
                $child = '' === $relative ? $name : $relative.'/'.$name;
                $this->collect($root, $child, $vendor, $stateTop, $entries, $bytes, $seen);
            }

            return;
        }
        if (!is_file($path)) {
            throw new \RuntimeException('An application input is not a regular file.');
        }
        $size = filesize($path);
        if (false === $size || $size > 16 * 1024 * 1024 || $bytes + $size > self::MAX_INPUT_BYTES) {
            throw new \RuntimeException('Preparation input size exceeds the supported bound.');
        }
        $hash = hash_file('sha256', $path);
        if (false === $hash) {
            throw new \RuntimeException('An application input is unreadable.');
        }
        $entries[$relative] = $hash;
        $bytes += $size;
    }

    public function readFile(string $root, string $relative, int $maximum): string
    {
        $relative = ProjectPath::relative($relative);
        $path = $root.'/'.$relative;
        $canonical = realpath($path);
        if (false === $canonical || !str_starts_with($canonical, $root.'/') || !is_file($path)
            || is_link($path) || !is_readable($path)) {
            throw new \RuntimeException('A required project file is missing, linked outside the project, or unreadable: '.$relative);
        }
        $size = filesize($path);
        if (false === $size || $size > $maximum) {
            throw new \RuntimeException('A project file exceeds its supported size: '.$relative);
        }
        $value = file_get_contents($path);
        if (false === $value || strlen($value) !== $size) {
            throw new \RuntimeException('A project file changed while it was being read: '.$relative);
        }

        return $value;
    }

    private function readJson(string $root, string $relative, int $maximum): array
    {
        try {
            $value = json_decode($this->readFile($root, $relative, $maximum), true, 128, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('Invalid project JSON: '.$relative);
        }
        if (!is_array($value)) {
            throw new \RuntimeException('Project JSON must contain an object or array: '.$relative);
        }

        return $value;
    }

    private static function excludedInput(string $relative): bool
    {
        foreach (explode('/', $relative) as $part) {
            if (str_starts_with($part, '.env')) {
                return true;
            }
        }

        return 'config/secrets' === $relative || str_starts_with($relative, 'config/secrets/');
    }

    public static function json(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }
}
