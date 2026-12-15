<?php

declare(strict_types=1);

namespace Minspec\Symple;

use Symfony\Component\Process\ExecutableFinder;

/** Host-only checks. The application service never needs the Docker CLI or socket. */
final readonly class DockerEnvironment
{
    public function __construct(private string $root, private string $bin)
    {
    }

    public function provider(string $provider, bool $allowDownload): array
    {
        $launcher = $this->root.'/'.$this->bin.'/symple-mago';
        if (!is_file($launcher)) {
            return self::failure('missing_entry_point', 'Install the symple-mago entry point with Composer in application PHP.');
        }
        if (!is_executable($launcher)) {
            return self::failure('launcher_unavailable', 'Check the host execute permission on symple-mago.');
        }
        if (null === (new ExecutableFinder())->find('docker')) {
            return self::failure('docker_missing', 'Run the provider check on a host with Docker on PATH.');
        }

        $output = '';
        $prefix = [$launcher, '--project-root', $this->root];
        if (!$allowDownload) {
            $image = ProbeCommand::run([...$prefix, 'image', $provider], $this->root, $output);
            $reference = trim($output);
            if ('completed' !== $image['status'] || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:@\/-]{0,511}$/D', $reference)) {
                return self::failure('launcher_unavailable', 'Check the installed symple-mago launcher on the host.') + $image;
            }
            $local = ProbeCommand::run(['docker', 'image', 'inspect', '--format', '{{.Id}}', $reference], $this->root, $output);
            if ('completed' !== $local['status']) {
                $engine = ProbeCommand::run(['docker', 'info', '--format', '{{.ServerVersion}}'], $this->root, $output);
                if ('completed' !== $engine['status']) {
                    return self::failure('docker_unavailable', 'Check the host Docker engine and current context.') + $engine;
                }

                return self::failure('image_unavailable', 'Prewarm on the host with '.$this->bin.'/symple-mago pull '.$provider.' and retry.') + $local;
            }
        }
        $result = ProbeCommand::run([...$prefix, 'version', $provider], $this->root, $output);

        return $result + ['summary' => 'completed' === $result['status']
            ? 'Provider version available.' : 'Retry the recorded provider command on the Docker host.'];
    }

    public function application(string $service, string $directory, bool $probe): array
    {
        $argv = ['docker', 'compose', 'exec', '-T', '--workdir', $directory, $service, 'php', './'.$this->bin.'/symple',
            'environment', '--runtime=application', '--probe', '--trust-project-code', '--format=json'];
        $context = ['runtime' => 'application', 'argv' => $argv];
        if (!$probe) {
            return $context + ['status' => 'not_probed', 'project_code_executed' => false];
        }
        if (null === (new ExecutableFinder())->find('docker')) {
            return $context + ['project_code_executed' => false] + self::failure('docker_missing', 'Run the combined check on the Docker host.');
        }
        $output = '';
        $running = ProbeCommand::run(['docker', 'compose', 'ps', '--status', 'running', '--quiet', $service], $this->root, $output);
        if ('completed' !== $running['status'] || '' === trim($output)) {
            return $context + ['project_code_executed' => false] + self::failure('service_unavailable', 'Check docker compose ps and the selected PHP service on the host.') + ['check' => $running];
        }

        $command = ProbeCommand::run($argv, $this->root, $output, 135);
        $response = json_decode($output, true);
        $data = $response['data'] ?? null;
        // Exit 2 carries ordinary incomplete application probes. Keep their evidence.
        if ('environment' !== ($response['operation'] ?? null) || 'application' !== ($data['runtime'] ?? null)
            || !is_array($data['probes'] ?? null) || !isset($data['probes']['mate'])
            || !is_bool($data['project_code_executed'] ?? null)
            || !in_array($command['exit_code'], [0, 2], true) || $command['output_truncated']
            || (0 === $command['exit_code'] ? 'completed' : 'incomplete') !== ($data['status'] ?? null)) {
            // Once Compose has been asked to run PHP, even a failed autoloader can have executed project code.
            return $context + ['project_code_executed' => true] + self::failure($command['reason'] ?? 'invalid_response',
                'Check the PHP runtime, application root and installed Symple version with the recorded Compose command.') + $command;
        }

        return $context + ['exit_code' => $command['exit_code']] + $data;
    }

    public function httpsPort(string $service): ?int
    {
        if (null === (new ExecutableFinder())->find('docker')) {
            return null;
        }
        $output = '';
        $result = ProbeCommand::run(['docker', 'compose', 'port', $service, '443'], $this->root, $output);
        if ('completed' === $result['status'] && preg_match('/:(\d{1,5})$/D', trim($output), $match)) {
            return (int) $match[1];
        }

        return null;
    }

    private static function failure(string $reason, string $summary): array
    {
        return ['status' => 'incomplete', 'reason' => $reason, 'summary' => $summary];
    }
}
