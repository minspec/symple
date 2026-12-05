<?php

declare(strict_types=1);

namespace Xormania\SymfonyDev;

use Symfony\Component\Process\Process;

/** Readiness is reported per enabled capability; presence and live observations stay separate. */
final class EnvironmentStatus
{
    private readonly ApplicationFiles $files;

    public function __construct(
        private readonly ProjectInspector $inspector,
        private readonly SymfonyPreparation $preparation,
        private readonly NativeTools $nativeTools,
    ) {
        $this->files = new ApplicationFiles($inspector);
    }

    public function inspect(string $directory, bool $probe = false, bool $trustProjectCode = false): array
    {
        $project = $this->files->project($directory);
        $root = $project['root'];
        /** @var Config $config */
        $config = $project['config'];
        if ($probe && !$trustProjectCode) {
            return [
                'status' => 'incomplete',
                'summary' => 'Runtime probes require --trust-project-code for the selected application.',
                'root' => $root,
                'changes' => [],
                'project_code_executed' => false,
                'next_steps' => ['Use existing application execution authorization to enable probes.'],
            ];
        }
        $has = static fn (string $package): bool => isset($project['packages'][$package]);
        $dependencies = DevelopmentDependencies::evaluate($project);
        $requirements = array_column($dependencies, null, 'package');
        $debug = array_column($requirements['symfony/debug-pack']['components'], null, 'package')['symfony/debug-bundle'];

        $capabilities = [
            'mate' => ['enabled' => true, 'installed' => $has('symfony/ai-mate'), 'configured' => is_file($root.'/mate/config.php'),
                'interface' => 'application CLI', 'observed' => 'not_probed'],
            'maker' => ['enabled' => $config->moduleEnabled('maker'), 'installed' => $has('symfony/maker-bundle'),
                'compatible' => $requirements['symfony/maker-bundle']['compatible'], 'configured' => is_file($root.'/bin/console'), 'observed' => 'not_probed'],
            'mago' => ['enabled' => $config->moduleEnabled('mago'), 'installed' => null, 'configured' => is_file($root.'/'.$config->magoConfig), 'observed' => 'not_probed'],
            'serena' => ['enabled' => $config->moduleEnabled('serena'), 'installed' => null, 'configured' => is_file($root.'/'.$config->localMcpPath()),
                'server_name' => $config->serverName, 'interface' => 'MCP stdio', 'observed' => 'not_probed'],
            'symfony_wiring' => $config->moduleEnabled('mago') ? $this->preparation->status($root) : ['enabled' => false, 'state' => 'disabled', 'fresh' => false],
            'profiler' => ['enabled' => $config->moduleEnabled('profiler'), 'installed' => $requirements['symfony/profiler-pack']['compatible'],
                'configured' => is_file($root.'/'.$project['profiler']['config']) ? true : null, 'observed' => 'not_probed'],
            'debug' => ['enabled' => $config->moduleEnabled('debug'), 'installed' => $has('symfony/debug-bundle'),
                'compatible' => $debug['compatible'], 'observed' => 'not_probed'],
            'browser' => ['enabled' => $config->moduleEnabled('browser'), 'configured' => is_file($root.'/'.$config->browserBridge), 'observed' => 'not_probed'],
            'monolog' => ['enabled' => $config->moduleEnabled('monolog'), 'installed' => $has('symfony/ai-monolog-mate-extension'), 'observed' => 'not_probed'],
        ];

        $ownership = new SetupOwnership($this->files);
        foreach (['serena', 'browser'] as $name) {
            if ($capabilities[$name]['enabled'] && $capabilities[$name]['configured']) {
                $capabilities[$name]['configured'] = $ownership->verifyClientConfiguration($root, $config, $name);
            }
        }

        $probes = [];
        if ($probe) {
            foreach (['maker', 'mate'] as $kind) {
                if ('maker' === $kind && !$config->moduleEnabled('maker')) {
                    continue;
                }
                $discovery = $this->nativeTools->discover($root, $kind, '', 10, true);
                $probes[$kind] = ['status' => $discovery['status'], 'summary' => $discovery['summary'] ?? 'Installed native metadata was read.',
                    'evidence' => $discovery['evidence'] ?? null, 'count' => $discovery['total'] ?? null];
                $capabilities[$kind]['observed'] = 'completed' === $discovery['status'] ? 'metadata_available' : 'probe_failed';
            }
            $launcher = $root.'/'.$project['bin'].'/symfony-dev-mago';
            foreach (['cli' => 'mago', 'serena' => 'serena'] as $provider => $capability) {
                if (!$config->moduleEnabled($capability)) {
                    continue;
                }
                $result = is_file($launcher) ? $this->command([$launcher, '--project-root', $root, 'version', $provider], $root)
                    : ['status' => 'incomplete', 'summary' => 'Installed symfony-dev-mago entry point is missing.'];
                $probes[$capability] = $result;
                $capabilities[$capability]['installed'] = 'completed' === $result['status'];
                $capabilities[$capability]['observed'] = 'completed' === $result['status'] ? 'provider_version_available' : 'probe_failed';
            }
            if ($config->moduleEnabled('debug') && $capabilities['debug']['compatible']) {
                $probes['debug'] = $this->command([PHP_BINARY, $root.'/bin/console', 'help', 'server:dump', '--env=dev', '--format=json', '--no-interaction'], $root);
                $capabilities['debug']['observed'] = 'completed' === $probes['debug']['status'] ? 'command_available' : 'probe_failed';
            }
            if ($config->moduleEnabled('profiler') && is_file($root.'/bin/console')) {
                $probes['profiler'] = $this->command([PHP_BINARY, $root.'/bin/console', 'debug:container', 'profiler', '--env=dev', '--format=json', '--no-interaction'], $root);
                $capabilities['profiler']['observed'] = 'completed' === $probes['profiler']['status'] ? 'service_available' : 'probe_failed';
            }
        }

        $next = [];
        if ([] !== DevelopmentDependencies::missing($dependencies)) {
            $next[] = 'Run Composer in the application PHP environment with development dependencies enabled.';
        }
        if (!$capabilities['mate']['configured']) {
            $next[] = 'Run vendor/bin/mate init and vendor/bin/mate discover --composer (or enable extra.symfony-dev.auto-setup: true) to initialize Symfony AI Mate.';
        }
        if ($config->moduleEnabled('mago') && !$capabilities['mago']['configured']) {
            $next[] = 'Review the application configuration with symfony-dev setup and apply it with setup --apply.';
        }
        if ($config->moduleEnabled('mago') && !($capabilities['symfony_wiring']['fresh'] ?? false)) {
            $next[] = 'Run symfony-dev prepare --trust-project-code after source, dependencies, or service changes.';
        }
        if (!$probe) {
            $next[] = 'Run symfony-dev environment --probe --trust-project-code to inspect native entry points.';
        }
        $failed = array_filter($probes, static fn (array $result): bool => 'completed' !== $result['status']);

        return [
            'status' => [] !== $failed ? 'incomplete' : 'completed',
            'summary' => $probe
                ? 'Development entry points probed; session and request evidence are reported separately.'
                : 'Development configuration inspected without running application code.',
            'root' => $root,
            'php_binary' => PHP_BINARY,
            'php_version' => PHP_VERSION,
            'vendor_directory' => $project['vendor'],
            'config' => $config->toArray(),
            'project_code_executed' => $probe,
            'capabilities' => $capabilities,
            'dependencies' => $dependencies,
            'probes' => $probes,
            'changes' => [],
            'next_steps' => $next,
        ];
    }

    private function command(array $argv, string $root): array
    {
        $process = new Process($argv, $root, ['APP_ENV' => 'dev', 'APP_DEBUG' => '1'], timeout: 30);
        $process->disableOutput();
        try {
            $process->run();

            return [
                'status' => $process->isSuccessful() ? 'completed' : 'incomplete',
                'argv' => $argv,
                'exit_code' => $process->getExitCode(),
                'summary' => $process->isSuccessful() ? 'Native entry point completed.' : 'Run this command in its owning runtime to inspect the failure.',
            ];
        } catch (\Throwable) {
            return ['status' => 'incomplete', 'argv' => $argv, 'exit_code' => null, 'summary' => 'Native entry point could not complete within its execution limit.'];
        }
    }
}
