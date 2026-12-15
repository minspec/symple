<?php

declare(strict_types=1);

namespace Minspec\Symple;

/** Shared operation/result contract consumed unchanged by the CLI and Mate adapters. */
final class Operations
{
    private readonly BrowserDiagnostics $browserDiagnostics;
    private readonly SymfonyPreparation $preparation;
    private readonly EnvironmentSetup $environmentSetup;
    private readonly EnvironmentStatus $environmentStatus;

    public function __construct(
        private readonly ProjectInspector $inspector,
        private readonly NativeTools $nativeTools,
        ?BrowserDiagnostics $browserDiagnostics = null,
        ?SymfonyPreparation $preparation = null,
        ?EnvironmentSetup $environmentSetup = null,
        ?EnvironmentStatus $environmentStatus = null,
    ) {
        $this->browserDiagnostics = $browserDiagnostics ?? new BrowserDiagnostics($inspector);
        $this->preparation = $preparation ?? new SymfonyPreparation($inspector);
        $this->environmentSetup = $environmentSetup ?? new EnvironmentSetup($inspector, $this->preparation);
        $this->environmentStatus = $environmentStatus ?? new EnvironmentStatus($inspector, $this->preparation, $nativeTools);
    }

    public static function create(): self
    {
        $inspector = new ProjectInspector();

        return new self($inspector, new NativeTools($inspector));
    }

    public function run(string $operation, array $arguments = []): array
    {
        $result = [
            'operation' => $operation,
            'status' => 'completed',
            'summary' => '',
            'reference' => null,
            'changes' => [],
            'data' => null,
        ];
        try {
            $version = class_exists(\Composer\InstalledVersions::class) && \Composer\InstalledVersions::isInstalled('minspec/symple')
                ? \Composer\InstalledVersions::getPrettyVersion('minspec/symple') : null;
            $result['reference'] = ['package' => 'minspec/symple', 'version' => $version];
            $root = (string) ($arguments['project_root'] ?? '');
            $result['data'] = match ($operation) {
                'inspect' => $this->inspector->inspect($root),
                'setup' => $this->environmentSetup->setup(
                    $root,
                    true === ($arguments['apply'] ?? false),
                    (string) ($arguments['client'] ?? 'none'),
                    (string) ($arguments['host_project_root'] ?? ''),
                    true === ($arguments['save_project_trust'] ?? false),
                    (string) ($arguments['server_name'] ?? ''),
                    (string) ($arguments['mcp_file'] ?? ''),
                    (string) ($arguments['mcp_format'] ?? ''),
                ),
                'detach' => $this->environmentSetup->detach($root, true === ($arguments['apply'] ?? false)),
                'environment' => $this->environmentStatus->inspect(
                    $root,
                    true === ($arguments['probe'] ?? false),
                    true === ($arguments['trust_project_code'] ?? false),
                    (string) ($arguments['runtime'] ?? 'native'),
                    (string) ($arguments['compose_service'] ?? 'php'),
                    (string) ($arguments['application_root'] ?? '/app'),
                ),
                'prepare' => $this->preparation->prepare($root, true === ($arguments['trust_project_code'] ?? false)),
                'tools' => $this->nativeTools->discover(
                    $root,
                    (string) ($arguments['kind'] ?? 'maker'),
                    (string) ($arguments['name'] ?? ''),
                    (int) ($arguments['limit'] ?? 20),
                    true === ($arguments['trust_project_code'] ?? false),
                ),
                'browser-diagnostics' => $this->browserDiagnostics->read($root, (string) ($arguments['path'] ?? '')),
                default => throw new \InvalidArgumentException('Unknown operation. Use inspect, setup, detach, environment, prepare, tools, or browser-diagnostics.'),
            };
            $result['status'] = $result['data']['status'] ?? 'completed';
            $result['changes'] = $result['data']['changes'] ?? [];
            $result['summary'] = $result['data']['summary'] ?? match ($operation) {
                'inspect' => 'Application metadata inspected; runtime behavior remains unverified.',
                default => 'Operation completed.',
            };
        } catch (\Throwable $e) {
            $result['status'] = 'failed';
            $result['summary'] = $e->getMessage();
            $result['error'] = ['type' => $e instanceof \InvalidArgumentException ? 'invalid_input' : 'operation_failed'];
        }

        return $result;
    }
}
