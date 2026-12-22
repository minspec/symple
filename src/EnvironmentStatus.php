<?php

declare(strict_types=1);

namespace Minspec\Symple;

use Minspec\Symple\Preparation\ProjectPath;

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

    public function inspect(
        string $directory,
        bool $probe = false,
        bool $trustProjectCode = false,
        string $runtime = 'native',
        string $composeService = 'php',
        string $applicationRoot = '/app',
    ): array {
        if (!in_array($runtime, ['native', 'host', 'application', 'symfony-docker'], true)) {
            throw new \InvalidArgumentException('Select native, host, application or symfony-docker as the runtime.');
        }
        if ('symfony-docker' === $runtime) {
            if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/D', $composeService) || !str_starts_with($applicationRoot, '/')) {
                throw new \InvalidArgumentException('Use a Compose service name and an absolute application root.');
            }
            $applicationRoot = '/'.ProjectPath::relative(substr($applicationRoot, 1));
        } elseif ('php' !== $composeService || '/app' !== $applicationRoot) {
            throw new \InvalidArgumentException('Compose options require the symfony-docker runtime.');
        }
        $project = $this->files->project($directory);
        $root = $project['root'];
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
        if ('symfony-docker' !== $runtime) {
            return $this->local($project, $runtime, $probe);
        }

        $docker = new DockerEnvironment($root, $project['bin']);
        $host = $this->local($project, 'host', $probe);
        $application = $docker->application($composeService, $applicationRoot, $probe);
        $host['https_port'] = $probe ? $docker->httpsPort($composeService) : null;

        return [
            'runtime' => $runtime,
            'status' => 'incomplete' === $host['status'] || 'incomplete' === $application['status'] ? 'incomplete' : 'completed',
            'summary' => $probe ? 'See host and application results for each check.' : 'Host files inspected. Compose will run only with trusted probes.',
            'root' => $root,
            'project_code_executed' => $host['project_code_executed'] || $application['project_code_executed'],
            'changes' => [],
            'runtimes' => ['host' => $host, 'application' => $application],
        ];
    }

    private function local(array $project, string $runtime, bool $probe): array
    {
        $root = $project['root'];
        /** @var Config $config */
        $config = $project['config'];
        $capabilities = $probes = $next = $dependencies = [];
        if ('host' !== $runtime) {
            $dependencies = DevelopmentDependencies::evaluate($config, $project['installedPackages']);
            [$capabilities, $probes, $next] = $this->applicationChecks($project, $dependencies, $runtime, $probe);
        }
        if ('application' !== $runtime) {
            [$host, $providers, $steps] = $this->hostChecks($project, $runtime, $probe);
            $capabilities += $host;
            $probes += $providers;
            $next = [...$next, ...$steps];
        }
        if (!$probe) {
            $next[] = 'Run symple environment --runtime='.$runtime.' --probe --trust-project-code to inspect entry points.';
        }
        foreach ($probes as $name => $result) {
            $probes[$name]['runtime'] = $runtime;
            if ('completed' !== $result['status']) {
                $next[] = $name.' ('.$runtime.') — '.($result['summary'] ?? 'Retry the recorded command.');
            }
        }
        $failed = array_filter($probes, static fn (array $result): bool => 'completed' !== $result['status']);

        return [
            'status' => [] !== $failed ? 'incomplete' : 'completed',
            'summary' => $probe
                ? 'Development entry points probed. Session and request evidence are reported separately.'
                : 'Development configuration inspected without running application code.',
            'root' => $root,
            'runtime' => $runtime,
            'php_binary' => PHP_BINARY,
            'php_version' => PHP_VERSION,
            'vendor_directory' => $project['vendor'],
            'config' => $config->toArray(),
            'project_code_executed' => array_any($probes, static fn (array $result): bool =>
                ($result['evidence']['project_code_executed'] ?? false) || array_key_exists('exit_code', $result)),
            'capabilities' => $capabilities,
            'dependencies' => $dependencies,
            'probes' => $probes,
            'changes' => [],
            'next_steps' => $next,
        ];
    }

    private function applicationChecks(array $project, array $dependencies, string $runtime, bool $probe): array
    {
        $root = $project['root'];
        /** @var Config $config */
        $config = $project['config'];
        $has = static fn (string $package): bool => null !== $project['installedPackages']->version($package);
        $requirements = array_column($dependencies, null, 'package');
        $debug = array_column($requirements['symfony/debug-pack']['components'], null, 'package')['symfony/debug-bundle'];

        $capabilities = [
            'mate' => ['enabled' => true, 'installed' => $has('symfony/ai-mate'), 'configured' => is_file($root.'/mate/config.php'),
                'interface' => 'application CLI', 'observed' => 'not_probed'],
            'maker' => ['enabled' => $config->moduleEnabled('maker'), 'installed' => $has('symfony/maker-bundle'),
                'compatible' => $requirements['symfony/maker-bundle']['compatible'], 'configured' => is_file($root.'/bin/console'), 'observed' => 'not_probed'],
            'symfony_wiring' => $config->moduleEnabled('mago') ? $this->preparation->status($root) : ['enabled' => false, 'state' => 'disabled', 'fresh' => false],
            'profiler' => ['enabled' => $config->moduleEnabled('profiler'), 'installed' => $requirements['symfony/profiler-pack']['compatible'],
                'configured' => is_file($root.'/'.$project['profiler']['config']) ? true : null, 'observed' => 'not_probed'],
            'debug' => ['enabled' => $config->moduleEnabled('debug'), 'installed' => $has('symfony/debug-bundle'),
                'compatible' => $debug['compatible'], 'observed' => 'not_probed'],
            'monolog' => ['enabled' => $config->moduleEnabled('monolog'), 'installed' => $has('symfony/ai-monolog-mate-extension'), 'observed' => 'not_probed'],
        ];

        $probes = $next = [];
        if ($probe) {
            foreach (['maker', 'mate'] as $kind) {
                if ('maker' === $kind && !$config->moduleEnabled('maker')) {
                    continue;
                }
                $discovery = $this->nativeTools->discover($root, $kind, '', 10, true);
                $probes[$kind] = ['status' => $discovery['status'], 'summary' => $discovery['summary'] ?? 'Installed native metadata was read.',
                    'reason' => $discovery['reason'] ?? null, 'entry_point' => $discovery['entry_point'] ?? null,
                    'evidence' => $discovery['evidence'] ?? null, 'count' => $discovery['total'] ?? null];
                $capabilities[$kind]['observed'] = 'completed' === $discovery['status'] ? 'metadata_available' : 'probe_failed';
            }
            if ($config->moduleEnabled('debug') && $capabilities['debug']['compatible']) {
                $probes['debug'] = $this->command([PHP_BINARY, $root.'/bin/console', 'help', 'server:dump', '--env=dev', '--format=json', '--no-interaction'], $root);
                $capabilities['debug']['observed'] = 'completed' === $probes['debug']['status'] ? 'command_available' : 'probe_failed';
            }
            if ($config->moduleEnabled('profiler') && (is_file($root.'/bin/console') || 'application' === $runtime)) {
                $probes['profiler'] = $this->command([PHP_BINARY, $root.'/bin/console', 'debug:container', 'profiler', '--env=dev', '--format=json', '--no-interaction'], $root);
                $capabilities['profiler']['observed'] = 'completed' === $probes['profiler']['status'] ? 'service_available' : 'probe_failed';
            }
        }

        if ([] !== DevelopmentDependencies::missing($dependencies)) {
            $next[] = 'Run Composer in the application PHP environment with development dependencies enabled.';
        }
        if (!$capabilities['mate']['configured']) {
            $next[] = 'Review how Mate writes instructions before running mate init and mate discover --composer in application PHP.';
        }
        if ($config->moduleEnabled('mago') && !($capabilities['symfony_wiring']['fresh'] ?? false)) {
            $next[] = 'Run symple prepare --trust-project-code in application PHP after source, dependency or service changes.';
        }

        return [$capabilities, $probes, $next];
    }

    private function hostChecks(array $project, string $runtime, bool $probe): array
    {
        $root = $project['root'];
        /** @var Config $config */
        $config = $project['config'];
        $capabilities = [
            'mago' => ['enabled' => $config->moduleEnabled('mago'), 'installed' => null, 'configured' => is_file($root.'/'.$config->magoConfig), 'observed' => 'not_probed'],
            'serena' => ['enabled' => $config->moduleEnabled('serena'), 'installed' => null, 'configured' => is_file($root.'/'.$config->localMcpPath()),
                'server_name' => $config->serverName, 'interface' => 'MCP stdio', 'observed' => 'not_probed'],
            'browser' => ['enabled' => $config->moduleEnabled('browser'), 'configured' => is_file($root.'/'.$config->browserBridge), 'observed' => 'not_probed'],
        ];
        $ownership = new SetupOwnership($this->files);
        foreach (['serena', 'browser'] as $name) {
            if ($capabilities[$name]['enabled'] && $capabilities[$name]['configured']) {
                $expected = 'host' === $runtime && 'serena' === $name ? $root.'/'.$project['bin'].'/symple-mago' : null;
                $capabilities[$name]['configured'] = $ownership->verifyClientConfiguration($root, $config, $name, $expected);
            }
        }

        $probes = $next = [];
        if ($probe) {
            $docker = new DockerEnvironment($root, $project['bin']);
            foreach (['cli' => 'mago', 'serena' => 'serena'] as $provider => $capability) {
                if (!$config->moduleEnabled($capability)) {
                    continue;
                }
                $result = $docker->provider($provider, 'native' === $runtime);
                $probes[$capability] = $result;
                if ('completed' === $result['status'] || 'native' === $runtime) {
                    $capabilities[$capability]['installed'] = 'completed' === $result['status'];
                }
                $capabilities[$capability]['observed'] = 'completed' === $result['status'] ? 'provider_version_available' : 'probe_failed';
            }
            if ('host' === $runtime && $config->moduleEnabled('browser')) {
                $browser = $root.'/'.$project['bin'].'/symple-browser';
                $probes['browser'] = $this->command([$browser, '--help'], $root);
                $capabilities['browser']['observed'] = 'completed' === $probes['browser']['status'] ? 'launcher_available' : 'probe_failed';
                $capabilities['browser']['playwright_test_manifest'] = is_file($root.'/node_modules/@playwright/test/package.json');
            }
        }

        if ($config->moduleEnabled('mago') && !$capabilities['mago']['configured']) {
            $next[] = 'Review the application configuration with symple setup before using setup --apply.';
        }
        if ('host' === $runtime && $config->moduleEnabled('serena') && !$capabilities['serena']['configured']) {
            $next[] = 'Check the local Serena binding against this checkout. Preview symple setup with the intended --host-project-root and client settings.';
        }

        return [$capabilities, $probes, $next];
    }

    private function command(array $argv, string $root): array
    {
        if (!is_file($argv[0]) || (PHP_BINARY === $argv[0] && !is_file($argv[1]))) {
            return ['status' => 'incomplete', 'reason' => 'missing_entry_point', 'argv' => $argv, 'summary' => 'Check the installed entry point in the recorded command.'];
        }
        $output = '';
        $result = ProbeCommand::run($argv, $root, $output, env: ['APP_ENV' => 'dev', 'APP_DEBUG' => '1']);

        return $result + ['summary' => 'completed' === $result['status']
            ? 'Native entry point completed.' : 'Retry the recorded command in its owning runtime.'];
    }
}
