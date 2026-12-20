<?php

declare(strict_types=1);

namespace Minspec\Symple;

use ByteKitsune\MagoSymfonyWiring\ContainerReferenceLoader;
use Minspec\Symple\Preparation\PreparationSnapshot;
use Symfony\Component\Process\Process;

/**
 * Prepares compiled development-container facts in the application's PHP runtime.
 * Honors extra.symple.state-dir and extra.symple.mago-config.
 */
final class SymfonyPreparation
{
    public const REQUIREMENTS = PreparationSnapshot::REQUIREMENTS;

    private readonly PreparationSnapshot $snapshot;

    public function __construct(private readonly ProjectInspector $inspector = new ProjectInspector())
    {
        $this->snapshot = new PreparationSnapshot();
    }

    public static function configurationFiles(string $vendorDirectory = 'vendor', string $stateDir = Config::DEFAULT_STATE_DIR): array
    {
        return PreparationSnapshot::configurationFiles($vendorDirectory, $stateDir);
    }

    public static function generatedConfiguration(string $content, string $stateDir = Config::DEFAULT_STATE_DIR): bool
    {
        return in_array($content, [PreparationSnapshot::NATIVE_CONFIG, PreparationSnapshot::activeConfig($stateDir)], true);
    }

    public function status(string $directory): array
    {
        $root = $this->inspector->root($directory);
        $layout = $this->snapshot->layout($root);
        $state = $this->snapshot->readiness($root);
        unset($state['generation']);
        $result = $this->result($root, $layout['state_dir'], $state['state'], $state['enabled'], $state['summary']);
        if ($state['fresh']) {
            $result['status'] = 'completed';
            $result['next_steps'] = [];
        }

        return array_replace($result, $state);
    }

    public function assertFresh(string $directory): array
    {
        $state = $this->status($directory);
        if (!$state['enabled'] || !$state['fresh']) {
            throw new \RuntimeException($state['summary'].' Run symple prepare in the application’s PHP environment.');
        }

        return $state;
    }

    public function prepare(string $directory, bool $trustProjectCode = false): array
    {
        $root = $this->inspector->root($directory);
        $layout = $this->snapshot->layout($root);
        $stateDir = $layout['state_dir'];
        $magoConfig = $layout['mago_config'];
        $paths = PreparationSnapshot::pathsFor($stateDir);
        $activeConfig = PreparationSnapshot::activeConfig($stateDir);

        $result = $this->result($root, $stateDir, 'unprepared', false, 'Symfony preparation requires execution of the trusted application’s PHP code.');
        $result['project_code_executed'] = false;
        if (!$trustProjectCode) {
            $result['next_steps'] = ['In an authorized, trusted application, run symple prepare --trust-project-code in its PHP environment.'];

            return $result;
        }

        $temporary = null;
        $lock = null;
        $attempt = null;
        $changes = [];
        try {
            $vendor = $this->vendorDirectory($root);
            $this->snapshot->dependencies($root, $vendor);
            $this->snapshot->checkWorker($root, $vendor, $stateDir);
            $config = $this->snapshot->readFile($root, $paths['config'], 65536);
            $result['enabled'] = $activeConfig === $config;
            if (!self::generatedConfiguration($config, $stateDir)) {
                throw new \RuntimeException('The owned Mago configuration has custom changes. Reconcile it with setup; preparation preserves it.');
            }
            $this->snapshot->readFile($root, 'bin/console', 1024 * 1024);
            $this->assertOwnedDirectory($root, $stateDir, $paths['directory']);
            $lockPath = $root.'/'.$paths['lock'];
            if (is_link($lockPath)) {
                throw new \RuntimeException('The preparation lock must not be a symbolic link.');
            }
            if (!is_file($lockPath)) {
                $created = fopen($lockPath, 'x');
                if (false === $created) {
                    throw new \RuntimeException('Cannot create the preparation lock. Retry if another preparation just started.');
                }
                chmod($lockPath, 0644);
                fclose($created);
            }
            $lock = fopen($lockPath, 'r');
            if (false === $lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException('Another Symfony preparation is running. Retry after it completes.');
            }
            $id = bin2hex(random_bytes(16));
            $attempt = ['schema' => 1, 'state' => 'preparing', 'enabled' => true, 'preparation_id' => $id];
            $this->publish($root, $stateDir, $paths, $paths['manifest'], PreparationSnapshot::json($attempt), $changes);
            $temporaryPath = $paths['directory'].'/.prepare-'.$id;
            if (!mkdir($root.'/'.$temporaryPath, 0700)) {
                throw new \RuntimeException('Cannot create private preparation storage.');
            }
            $temporary = $temporaryPath;

            $before = $this->snapshot->snapshot($root, $vendor, $activeConfig, $stateDir, $magoConfig);
            $console = [PHP_BINARY, $root.'/bin/console', 'debug:container', '--env=dev', '--format=json', '--no-interaction', '--no-ansi'];
            $result['project_code_executed'] = true;
            $this->capture([...$console, '--types'], $root, $root.'/'.$temporary.'/types.json');
            $this->capture($console, $root, $root.'/'.$temporary.'/services.json');
            $exporter = $vendor.'/byte-kitsune/mago-symfony-wiring/bin/create-container-reference.php';
            $this->capture([
                PHP_BINARY,
                $root.'/'.$exporter,
                '--types='.$root.'/'.$temporary.'/types.json',
                '--services='.$root.'/'.$temporary.'/services.json',
                '--autoload='.$root.'/'.$vendor.'/autoload.php',
            ], $root, $root.'/'.$temporary.'/reference.json');
            $reference = $this->snapshot->readFile($root, $temporary.'/reference.json', PreparationSnapshot::MAX_OUTPUT_BYTES);
            (new ContainerReferenceLoader($root, $temporary.'/reference.json'))->load();
            $containerData = json_decode($reference, true, 64, JSON_THROW_ON_ERROR);

            $routes = $this->captureOptionalJson(
                [PHP_BINARY, $root.'/bin/console', 'debug:router', '--env=dev', '--format=json', '--no-interaction', '--no-ansi'],
                $root,
                $root.'/'.$temporary.'/router.json',
            );
            $events = $this->captureOptionalJson(
                [PHP_BINARY, $root.'/bin/console', 'debug:event-dispatcher', '--env=dev', '--format=json', '--no-interaction', '--no-ansi'],
                $root,
                $root.'/'.$temporary.'/events.json',
            );
            $messenger = $this->captureOptionalJson(
                [PHP_BINARY, $root.'/bin/console', 'debug:messenger', '--env=dev', '--format=json', '--no-interaction', '--no-ansi'],
                $root,
                $root.'/'.$temporary.'/messenger.json',
            );
            $twigDebug = $this->captureOptionalJson(
                [PHP_BINARY, $root.'/bin/console', 'debug:twig', '--env=dev', '--format=json', '--no-interaction', '--no-ansi'],
                $root,
                $root.'/'.$temporary.'/twig.json',
            );
            $graphData = (new SymfonyGraphBuilder())->build(
                $root,
                is_array($containerData) ? $containerData : [],
                $routes,
                $events,
                $messenger,
                $twigDebug,
            );
            $graph = PreparationSnapshot::json($graphData);

            $after = $this->snapshot->snapshot($root, $vendor, $activeConfig, $stateDir, $magoConfig);
            if (!hash_equals($before['sha256'], $after['sha256'])
                || $config !== $this->snapshot->readFile($root, $paths['config'], 65536)) {
                throw new \RuntimeException('Application inputs changed during preparation. Retry after the changes finish.');
            }

            $manifest = [
                'schema' => 1,
                'state' => 'ready',
                'enabled' => true,
                'preparation_id' => $id,
                'prepared_at' => gmdate('c'),
                'environment' => 'dev',
                'debug' => true,
                'vendor_directory' => $vendor,
                'php_version' => PHP_VERSION,
                'dependencies' => self::REQUIREMENTS,
                'reference_sha256' => hash('sha256', $reference),
                'graph_sha256' => hash('sha256', $graph),
                'inputs_sha256' => $after['sha256'],
                'input_files' => $after['files'],
                'inputs_scope' => $result['inputs_scope'],
            ];
            $this->publish($root, $stateDir, $paths, $paths['reference'], $reference, $changes);
            $this->publish($root, $stateDir, $paths, $paths['graph'], $graph, $changes);
            if ($config !== $activeConfig) {
                $this->publish($root, $stateDir, $paths, $paths['config'], $activeConfig, $changes);
            }
            $this->publish($root, $stateDir, $paths, $paths['manifest'], PreparationSnapshot::json($manifest), $changes);

            $evolution = null;
            try {
                $intel = new ApplicationIntelligence($this->inspector);
                $ecosystem = $intel->detectEcosystem($root);
                $anomalies = $intel->detectAnomalies($root, $stateDir, $graphData, $ecosystem);
                $recorded = (new EvolutionLedger())->record(
                    $root,
                    $stateDir,
                    $id,
                    $manifest['graph_sha256'],
                    $graphData,
                    $ecosystem,
                    $anomalies,
                );
                $evolution = [
                    'recorded_at' => $recorded['recorded_at'] ?? null,
                    'anomaly_counts' => $recorded['anomaly_counts'] ?? null,
                    'delta' => $recorded['delta'] ?? null,
                ];
            } catch (\Throwable) {
                // Evolution ledger recording is additive and never blocks preparation publication.
            }

            return array_replace($result, [
                'status' => 'completed',
                'state' => 'ready',
                'enabled' => true,
                'fresh' => true,
                'preparation_id' => $id,
                'prepared_at' => $manifest['prepared_at'],
                'summary' => 'Prepared sanitized Symfony development-container facts and enabled the wiring worker.',
                'changes' => array_values($changes),
                'source_files' => $after['files'],
                'evolution' => $evolution,
                'next_steps' => [
                    'Ensure '.$magoConfig.' extends "'.$paths['config'].'".',
                    'The packaged Serena graph interface restarts its language server for this preparation.',
                    'Run the application’s tests and a fresh request to verify runtime behavior.',
                ],
            ]);
        } catch (\Throwable $error) {
            if (null !== $attempt) {
                $attempt['state'] = 'failed';
                try {
                    $this->publish($root, $stateDir, $paths, $paths['manifest'], PreparationSnapshot::json($attempt), $changes);
                } catch (\Throwable) {
                }
            }

            return array_replace($result, [
                'status' => 'incomplete',
                'state' => 'unavailable',
                'fresh' => false,
                'summary' => $error->getMessage(),
                'changes' => array_values($changes),
                'next_steps' => [
                    'Run setup to inspect the required dependencies and owned configuration.',
                    'Diagnose Symfony Console in the application’s PHP environment, then run symple prepare --trust-project-code again.',
                    'Existing profiles and logs remain available for diagnosis; preparation does not clear them.',
                ],
            ]);
        } finally {
            if (null !== $temporary) {
                foreach (['types.json', 'services.json', 'reference.json', 'router.json', 'events.json', 'messenger.json', 'twig.json'] as $file) {
                    $path = $root.'/'.$temporary.'/'.$file;
                    if (is_file($path) || is_link($path)) {
                        unlink($path);
                    }
                }
                if (is_dir($root.'/'.$temporary)) {
                    rmdir($root.'/'.$temporary);
                }
            }
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    public function vendorDirectory(string $directory): string
    {
        return $this->snapshot->vendorDirectory($this->inspector->root($directory));
    }

    private function capture(array $argv, string $root, string $destination): void
    {
        $output = fopen($destination, 'xb');
        if (false === $output) {
            throw new \RuntimeException('Cannot capture private Symfony metadata.');
        }
        chmod($destination, 0600);
        $bytes = 0;
        $process = new Process($argv, $root, ['APP_ENV' => 'dev', 'APP_DEBUG' => '1'], timeout: 120);
        $process->disableOutput();
        try {
            $process->run(static function (string $type, string $chunk) use ($output, &$bytes): void {
                if (Process::OUT !== $type) {
                    return;
                }
                $bytes += strlen($chunk);
                if ($bytes > PreparationSnapshot::MAX_OUTPUT_BYTES || fwrite($output, $chunk) !== strlen($chunk)) {
                    throw new \RuntimeException('Symfony metadata exceeded its output bound or could not be captured.');
                }
            });
            if (!$process->isSuccessful()) {
                throw new \RuntimeException('Symfony metadata command failed. Run debug:container in the application’s PHP environment to diagnose it.');
            }
        } finally {
            if ($process->isRunning()) {
                $process->stop(0);
            }
            fclose($output);
        }
    }

    /** @return array<string, mixed>|null */
    private function captureOptionalJson(array $argv, string $root, string $destination): ?array
    {
        try {
            $this->capture($argv, $root, $destination);
            $bytes = file_get_contents($destination);
            if (false === $bytes || '' === trim($bytes)) {
                return null;
            }
            $decoded = json_decode($bytes, true, 128, JSON_THROW_ON_ERROR);

            return is_array($decoded) ? $decoded : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function assertOwnedDirectory(string $root, string $stateDir, string $magoDir): void
    {
        foreach ([$stateDir, $magoDir] as $relative) {
            $path = $root.'/'.$relative;
            if (!is_dir($path) || is_link($path) || realpath($path) !== $path) {
                throw new \RuntimeException('Run setup to create regular application-owned '.$magoDir.' directories.');
            }
        }
    }

    private function writeAtomic(string $root, string $stateDir, array $paths, string $relative, string $content): void
    {
        $this->assertOwnedDirectory($root, $stateDir, $paths['directory']);
        $path = $root.'/'.$relative;
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new \RuntimeException('Refusing to replace a linked or non-file preparation artifact.');
        }
        $temporary = $root.'/'.$paths['directory'].'/.tmp-'.bin2hex(random_bytes(12));
        $handle = fopen($temporary, 'xb');
        if (false === $handle) {
            throw new \RuntimeException('Cannot write the preparation artifact.');
        }
        try {
            chmod($temporary, 0644);
            if (fwrite($handle, $content) !== strlen($content) || !fflush($handle)) {
                throw new \RuntimeException('Cannot complete the preparation artifact.');
            }
            fclose($handle);
            $handle = null;
            if (!rename($temporary, $path)) {
                throw new \RuntimeException('Cannot publish the preparation artifact.');
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function result(string $root, string $stateDir, string $state, bool $enabled, string $summary): array
    {
        $paths = PreparationSnapshot::pathsFor($stateDir);

        return [
            'status' => 'incomplete',
            'state' => $state,
            'enabled' => $enabled,
            'fresh' => false,
            'preparation_id' => null,
            'summary' => $summary,
            'root' => $root,
            'changes' => [],
            'paths' => [
                'configuration' => $paths['config'],
                'worker' => $paths['worker'],
                'reference' => $paths['reference'],
                'graph' => $paths['graph'],
                'evolution' => $paths['evolution'],
                'invariants' => $paths['invariants'],
                'manifest' => $paths['manifest'],
            ],
            'inputs_scope' => [
                'Application src/config/templates/tests/translations/assets/controllers and Composer autoload paths, Composer metadata, SDK/wiring source, root Mago config, and owned Mago configuration.',
                'Imported service or Mago configuration outside those tracked paths requires an explicit refresh after changes.',
                'Environment variable values, .env.local/override files and Symfony’s secrets directory are not inspected (only root .env template key names are tracked). Prepare again after runtime environment changes.',
                'Compiled facts describe the dev container; profiles and logs remain historical observations.',
            ],
            'next_steps' => ['Run symple prepare --trust-project-code in the application’s PHP environment.'],
        ];
    }

    private function publish(string $root, string $stateDir, array $paths, string $relative, string $content, array &$changes): void
    {
        $change = $changes[$relative] ?? ['path' => $relative, 'action' => is_file($root.'/'.$relative) ? 'update' : 'create'];
        if ($paths['config'] === $relative) {
            $project = (new ApplicationFiles($this->inspector))->project($root);
            (new SetupOwnership(new ApplicationFiles($this->inspector)))->recordPreparedConfiguration($root, $project['config'], $content);
        }
        $this->writeAtomic($root, $stateDir, $paths, $relative, $content);
        $changes[$relative] = $change;
    }
}
