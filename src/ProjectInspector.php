<?php

declare(strict_types=1);

namespace Minspec\Symple;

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
        'minspec/symple',
    ];

    public function inspect(string $directory): array
    {
        $files = new ApplicationFiles($this);
        $project = $files->project($directory);
        $root = $project['root'];
        $composer = $project['composer'];
        $config = $project['config'];
        $lock = $files->path($root, 'composer.lock');
        $locked = is_file($lock) ? $files->json($lock) : [];
        $lockedPackages = new InstalledPackages(array_merge($locked['packages'] ?? [], $locked['packages-dev'] ?? []));

        $packages = [];
        foreach (self::PACKAGES as $name) {
            $placement = isset($composer['require'][$name]) ? 'require' : (isset($composer['require-dev'][$name]) ? 'require-dev' : null);
            $packages[$name] = [
                'declared_in' => $placement,
                'constraint' => null === $placement ? null : $composer[$placement][$name],
                'installed_version' => $project['installedPackages']->version($name),
                'locked_version' => $lockedPackages->version($name),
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
            'installed_metadata_available' => $project['installed_metadata_available'],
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
}
