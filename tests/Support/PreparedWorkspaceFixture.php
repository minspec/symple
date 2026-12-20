<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Support;

use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\SymfonyGraphBuilder;
use Minspec\Symple\SymfonyPreparation;

/**
 * Shared reusable workspace fixture builder for PHPUnit suites.
 *
 * Eliminates duplicated manual preparation manifest/reference/graph construction
 * across tests and provides explicit builders for prepared, unprepared, stale,
 * corrupt, and partially available workspace states.
 */
final class PreparedWorkspaceFixture
{
    public function __construct(
        private readonly string $root,
        private readonly string $stateDir = '.symple',
        private readonly string $vendorDir = 'vendor',
    ) {
        if (!is_dir($this->root)) {
            mkdir($this->root, 0777, true);
        }
    }

    public function root(): string
    {
        return $this->root;
    }

    /** @param array<string, string> $files */
    public function writeFiles(array $files): self
    {
        foreach ($files as $relative => $content) {
            $abs = $this->root.'/'.$relative;
            if (!is_dir(dirname($abs))) {
                mkdir(dirname($abs), 0777, true);
            }
            file_put_contents($abs, $content);
        }

        return $this;
    }

    /**
     * Write standard Composer metadata, bin/console, mago.toml, and pinned vendor stubs.
     *
     * @param list<array{name: string, version: string}> $extraPackages
     * @param array<string, mixed>                       $composerOverrides
     */
    public function writeBaseSkeleton(
        string $name = 'acme/fixture',
        array $extraPackages = [],
        array $composerOverrides = [],
    ): self {
        $composer = array_replace_recursive([
            'name' => $name,
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
        ], $composerOverrides);

        if ('.symple' !== $this->stateDir) {
            $composer['extra']['symple']['state-dir'] = $this->stateDir;
        }

        $this->writeFiles([
            'composer.json' => json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
            'composer.lock' => "{}\n",
            'bin/console' => "#!/usr/bin/env php\n<?php\n",
            'mago.toml' => sprintf("extends = [\"%s/mago/config.toml\"]\n", $this->stateDir),
            $this->vendorDir.'/autoload.php' => "<?php\n",
            $this->vendorDir.'/carthage-software/mago/composer/src/Sdk/Worker.php' => "<?php\n",
            $this->vendorDir.'/byte-kitsune/mago-symfony-wiring/src/Extension.php' => "<?php\n",
            $this->vendorDir.'/byte-kitsune/mago-symfony-wiring/bin/create-container-reference.php' => "<?php\n",
        ]);

        return $this->writeInstalledPackages($extraPackages);
    }

    /** @param list<array{name: string, version: string}> $extraPackages */
    public function writeInstalledPackages(array $extraPackages = []): self
    {
        $packages = [
            ['name' => 'carthage-software/mago', 'version' => PreparationSnapshot::REQUIREMENTS['carthage-software/mago']],
            ['name' => 'byte-kitsune/mago-symfony-wiring', 'version' => PreparationSnapshot::REQUIREMENTS['byte-kitsune/mago-symfony-wiring']],
            ...$extraPackages,
        ];

        return $this->writeFiles([
            $this->vendorDir.'/composer/installed.json' => json_encode(
                ['packages' => $packages],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            )."\n",
        ]);
    }

    /** Write owned Symple Mago configuration files and activate wiring config. */
    public function writeActiveConfiguration(): self
    {
        $this->writeFiles(SymfonyPreparation::configurationFiles($this->vendorDir, $this->stateDir));
        $paths = PreparationSnapshot::pathsFor($this->stateDir);

        return $this->writeFiles([
            $paths['config'] => PreparationSnapshot::activeConfig($this->stateDir),
        ]);
    }

    /**
     * Publish container reference, optional compiled semantic graph, and a verified preparation manifest.
     *
     * @param array<string, mixed>      $container
     * @param array<string, mixed>|null $routes
     * @param array<string, mixed>|null $events
     * @param array<string, mixed>|null $messenger
     * @param array<string, mixed>|null $twigDebug
     * @param array<string, mixed>|null $explicitGraphData Pass pre-built graph array to skip SymfonyGraphBuilder
     *
     * @return array<string, mixed>|null The published graph array (or null when publishGraph=false)
     */
    public function publishPrepared(
        array $container = [],
        bool $publishGraph = true,
        ?array $routes = [],
        ?array $events = [],
        ?array $messenger = [],
        ?array $twigDebug = [],
        ?array $explicitGraphData = null,
        string $preparationId = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
        string $preparedAt = '2026-12-19T00:00:00+00:00',
    ): ?array {
        $this->writeActiveConfiguration();
        $paths = PreparationSnapshot::pathsFor($this->stateDir);

        $referencePayload = array_replace([
            'schema_version' => '3',
            'environment' => 'dev',
            'scope' => 'compiled_container_autowiring',
            'definitions' => [],
            'aliases' => [],
        ], $container);
        $referenceBytes = json_encode($referencePayload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $this->writeFiles([$paths['reference'] => $referenceBytes]);

        $graphData = null;
        $graphBytes = null;
        if ($publishGraph) {
            $graphData = $explicitGraphData ?? (new SymfonyGraphBuilder())->build(
                $this->root,
                $referencePayload,
                $routes,
                $events,
                $messenger,
                $twigDebug,
            );
            $graphBytes = PreparationSnapshot::json($graphData);
            $this->writeFiles([$paths['graph'] => $graphBytes]);
        }

        $this->refreshManifest($preparationId, $preparedAt);

        return $graphData;
    }

    /**
     * Re-hash tracked inputs and existing reference/graph artifacts into a fresh preparation manifest.
     *
     * @param array{sha256: string, files: int, bytes: int}|null $inputsSnapshot Optional precomputed snapshot for fast loops
     */
    public function refreshManifest(
        string $preparationId = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
        string $preparedAt = '2026-12-19T00:00:00+00:00',
        ?string $referenceSha256 = null,
        ?array $inputsSnapshot = null,
    ): self {
        $paths = PreparationSnapshot::pathsFor($this->stateDir);
        $refPath = $this->root.'/'.$paths['reference'];
        $refSha = $referenceSha256 ?? hash('sha256', (string) file_get_contents($refPath));

        $snapshot = $inputsSnapshot ?? (new PreparationSnapshot())->snapshot($this->root, $this->vendorDir, null, $this->stateDir);
        $manifest = [
            'schema' => 1,
            'state' => 'ready',
            'enabled' => true,
            'preparation_id' => $preparationId,
            'prepared_at' => $preparedAt,
            'environment' => 'dev',
            'debug' => true,
            'vendor_directory' => $this->vendorDir,
            'php_version' => PHP_VERSION,
            'dependencies' => SymfonyPreparation::REQUIREMENTS,
            'reference_sha256' => $refSha,
            'inputs_sha256' => $snapshot['sha256'],
            'input_files' => $snapshot['files'],
        ];

        $graphPath = $this->root.'/'.$paths['graph'];
        if (is_file($graphPath)) {
            $manifest['graph_sha256'] = hash('sha256', (string) file_get_contents($graphPath));
        }

        return $this->writeFiles([$paths['manifest'] => PreparationSnapshot::json($manifest)]);
    }

    /**
     * Publish an explicit raw graph payload alongside a fresh manifest (useful for exhaustive resolution tests).
     *
     * @param array<string, array<string, mixed>>               $nodes
     * @param list<array<string, mixed>>                        $edges
     * @param array{sha256: string, files: int, bytes: int}|null $inputsSnapshot
     */
    public function publishRawGraph(
        array $nodes,
        array $edges = [],
        ?string $referenceSha256 = null,
        ?array $inputsSnapshot = null,
        string $preparationId = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
    ): self {
        $paths = PreparationSnapshot::pathsFor($this->stateDir);
        $graphBytes = PreparationSnapshot::json([
            'schema_version' => '1',
            'environment' => 'dev',
            'nodes' => $nodes,
            'edges' => $edges,
            'graph_complete' => true,
            'incomplete_files' => [],
            'dynamic_edges' => [],
            'sources' => ['container' => true],
        ]);
        $this->writeFiles([$paths['graph'] => $graphBytes]);

        return $this->refreshManifest($preparationId, '2026-12-19T00:00:00+00:00', $referenceSha256, $inputsSnapshot);
    }

    /** Mutate a tracked source file after preparation to produce a stale workspace state. */
    public function markStale(string $relativePath = 'src/StaleMarker.php', string $content = "<?php\n// stale\n"): self
    {
        return $this->writeFiles([$relativePath => $content]);
    }

    /** Corrupt the preparation manifest JSON to produce a corrupt/unavailable workspace state. */
    public function writeCorruptManifest(string $raw = "{not-valid-json\n"): self
    {
        $paths = PreparationSnapshot::pathsFor($this->stateDir);

        return $this->writeFiles([$paths['manifest'] => $raw]);
    }

    /**
     * Write a browser-diagnostics.json capture under var/symple/ (or custom relative path).
     *
     * @param list<array<string, mixed>> $responses
     * @param list<array<string, mixed>> $requestFailures
     * @param list<array<string, mixed>> $pageErrors
     */
    public function writeBrowserDiagnostics(
        array $responses,
        array $requestFailures = [],
        array $pageErrors = [],
        string $path = 'var/symple/browser-diagnostics.json',
    ): self {
        return $this->writeFiles([
            $path => json_encode([
                'version' => 1,
                'responses' => $responses,
                'requestFailures' => $requestFailures,
                'pageErrors' => $pageErrors,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
        ]);
    }

    /**
     * Shared OrderController + Twig + browser-diagnostics prepared application preset
     * used across multi-plane overlay drift and CLI/Mate surface parity suites.
     *
     * @param array<string, string> $extraFiles
     *
     * @return array{controller: string, buffered_controller: string, twig: string}
     */
    public function publishOrderOverlayApp(
        string $name = 'acme/order-overlay',
        array $extraFiles = [],
        string $routeMethods = 'GET|POST',
        string $preparationId = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    ): array {
        $methodsAttr = str_contains($routeMethods, '|')
            ? "['".implode("', '", explode('|', $routeMethods))."']"
            : "['".$routeMethods."']";
        $diskController = <<<PHP
<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class OrderController extends AbstractController
{
    #[Route('/checkout', name: 'order_checkout', methods: {$methodsAttr})]
    public function checkout(): Response
    {
        return \$this->render('order/nav.html.twig');
    }
}
PHP;
        $bufferedController = str_replace("name: 'order_checkout'", "name: 'billing_checkout'", $diskController);
        $twig = "<a href=\"{{ path('order_checkout') }}\">Checkout</a>\n";

        $this->writeBaseSkeleton($name, [
            ['name' => 'symfony/framework-bundle', 'version' => '8.0.5'],
            ['name' => 'symfony/twig-bundle', 'version' => '8.0.5'],
        ])
            ->writeFiles([
                'src/Controller/OrderController.php' => $diskController,
                'templates/order/nav.html.twig' => $twig,
            ] + $extraFiles)
            ->writeBrowserDiagnostics([[
                'requestId' => 1,
                'method' => 'GET',
                'url' => 'http://localhost/checkout',
                'turboFrame' => null,
                'token' => 'tok200checkout',
                'status' => 200,
            ]])
            ->publishPrepared(
                container: [
                    'definitions' => [
                        'App\\Controller\\OrderController' => [
                            'class' => 'App\\Controller\\OrderController',
                            'arguments' => [],
                            'tags' => [],
                        ],
                    ],
                    'aliases' => [],
                ],
                publishGraph: true,
                routes: [
                    'order_checkout' => [
                        'path' => '/checkout',
                        'method' => $routeMethods,
                        'host' => 'ANY',
                        'scheme' => 'ANY',
                        'defaults' => ['_controller' => 'App\\Controller\\OrderController::checkout'],
                    ],
                ],
                preparationId: $preparationId,
            );

        return [
            'controller' => $diskController,
            'buffered_controller' => $bufferedController,
            'twig' => $twig,
        ];
    }
}
