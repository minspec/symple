<?php

declare(strict_types=1);

namespace Xormania\SymfonyDev;

final class ProjectInspector
{
    private const PACKAGES = [
        'symfony/framework-bundle',
        'symfony/maker-bundle',
        'symfony/debug-pack',
        'symfony/profiler-pack',
        'symfony/ai-mate',
        'symfony/ai-symfony-mate-extension',
        'symfony/ai-monolog-mate-extension',
        'carthage-software/mago',
        'byte-kitsune/mago-symfony-wiring',
        'xormania/symfony-dev',
    ];

    public function inspect(string $directory): array
    {
        $root = $this->root($directory);
        $project = (new ApplicationFiles($this))->project($root);
        $composer = $project['composer'];
        $config = $project['config'];
        $installedPath = $root.'/'.$project['vendor'].'/composer/installed.json';
        $installed = is_file($installedPath) ? $this->readJson($installedPath) : null;
        $installedPackages = null === $installed ? [] : ($installed['packages'] ?? $installed);
        $locked = is_file($root.'/composer.lock') ? $this->readJson($root.'/composer.lock') : [];

        $packages = [];
        foreach (self::PACKAGES as $name) {
            $placement = isset($composer['require'][$name]) ? 'require' : (isset($composer['require-dev'][$name]) ? 'require-dev' : null);
            $packages[$name] = [
                'declared_in' => $placement,
                'constraint' => null === $placement ? null : $composer[$placement][$name],
                'installed_version' => $this->version($installedPackages, $name),
                'locked_version' => $this->version(array_merge($locked['packages'] ?? [], $locked['packages-dev'] ?? []), $name),
            ];
        }

        $configuration = [];
        foreach ([
            'bin/console',
            'config/bundles.php',
            'config/services.yaml',
            'config/services.php',
            $config->magoConfig,
            $config->localMcpPath(),
            $config->browserBridge,
            $project['profiler']['config'],
            'mate/config.php',
            'mate/extensions.php',
            $project['bin'].'/mate',
        ] as $path) {
            $configuration[$path] = is_file($root.'/'.$path);
        }

        return [
            'root' => $root,
            'php_binary' => PHP_BINARY,
            'php_version' => PHP_VERSION,
            'vendor_directory' => $project['vendor'],
            'bin_directory' => $project['bin'],
            'config' => $config->toArray(),
            'packages' => $packages,
            'installed_metadata_available' => null !== $installed,
            'configuration' => $configuration,
            'limitations' => [
                'No application code was booted.',
                'Configuration presence does not establish registration or successful execution.',
                'Locked versions describe dependency resolution; installed versions describe vendor metadata.',
            ],
        ];
    }

    public function root(string $directory): string
    {
        $root = realpath($directory);
        if (false === $root || !is_dir($root) || !is_file($root.'/composer.json')) {
            throw new \InvalidArgumentException('Select an existing application root containing composer.json with --project-root (or Mate root configuration).');
        }

        return $root;
    }

    private function readJson(string $file): array
    {
        if (!is_readable($file) || filesize($file) > 16 * 1024 * 1024) {
            throw new \RuntimeException('Project JSON file is unreadable or exceeds 16 MiB: '.$file);
        }
        try {
            $value = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Invalid project JSON: '.$file, 0, $e);
        }
        if (!is_array($value)) {
            throw new \RuntimeException('Expected JSON object or package list: '.$file);
        }

        return $value;
    }

    private function version(array $packages, string $name): ?string
    {
        foreach ($packages as $package) {
            if (is_array($package) && ($package['name'] ?? null) === $name) {
                return isset($package['version']) ? (string) $package['version'] : null;
            }
        }

        return null;
    }
}
