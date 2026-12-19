<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\Console\Application;
use Minspec\Symple\Mate\Capabilities;
use Minspec\Symple\Operations;
use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\SymfonyGraphBuilder;
use Minspec\Symple\SymfonyPreparation;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class SymfonyGraphTest extends TestCase
{
    private string $directory;
    private string $root;
    private Operations $operations;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/symple-graph-'.bin2hex(random_bytes(8));
        $this->root = $this->directory.'/app';
        mkdir($this->root, 0777, true);
        $this->operations = Operations::create();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testBuilderExtractsMultiLayerGraphFromAstAndCompiledMetadata(): void
    {
        $this->writeApplicationSources();
        $graph = (new SymfonyGraphBuilder())->build(
            $this->root,
            $this->sampleContainerReference(),
            $this->sampleRoutes(),
            $this->sampleEvents(),
            $this->sampleMessenger(),
        );

        self::assertSame('1', $graph['schema_version']);
        self::assertTrue($graph['sources']['container']);
        self::assertTrue($graph['sources']['router']);
        self::assertTrue($graph['sources']['event_dispatcher']);
        self::assertTrue($graph['sources']['messenger']);
        self::assertTrue($graph['sources']['php_ast']);
        self::assertTrue($graph['sources']['twig_ast']);

        $edges = array_map(
            static fn (array $e): array => [$e['from'], $e['kind'], $e['to']],
            $graph['edges'],
        );

        // DI container + PHP AST edges
        self::assertContains(['service:App\\Contract', 'aliases', 'service:App\\LocalGateway'], $edges);
        self::assertContains(['service:App\\Consumer', 'injects', 'service:App\\Contract'], $edges);
        self::assertContains(['service:App\\LocalGateway', 'implemented_by', 'symbol:App\\LocalGateway'], $edges);
        self::assertContains(['symbol:App\\LocalGateway', 'implements', 'symbol:App\\Contract'], $edges);

        // Route + Controller + Twig AST cross-layer edges (zero regex)
        self::assertContains(['route:app_home', 'handled_by', 'symbol:App\\Controller\\HomeController::index'], $edges);
        self::assertContains(['symbol:App\\Controller\\HomeController::index', 'declares_route', 'route:app_home'], $edges);
        self::assertContains(['symbol:App\\Controller\\HomeController::index', 'renders', 'template:home.html.twig'], $edges);
        self::assertContains(['symbol:App\\Controller\\HomeController::index', 'references_route', 'route:app_checkout'], $edges);
        self::assertContains(['template:home.html.twig', 'extends', 'template:base.html.twig'], $edges);
        self::assertContains(['template:home.html.twig', 'includes', 'template:partials/nav.html.twig'], $edges);
        self::assertContains(['template:home.html.twig', 'references_route', 'route:app_checkout'], $edges);
        self::assertSame(['body'], $graph['nodes']['template:home.html.twig']['blocks']);

        // Events, Commands, and Messenger edges
        self::assertContains(['symbol:App\\EventListener\\AuditListener::onRequest', 'listens_to', 'event:kernel.request'], $edges);
        self::assertContains(['command:app:sync', 'handled_by', 'symbol:App\\Command\\SyncCommand'], $edges);
        self::assertContains(['symbol:App\\Handler\\SendReceiptHandler::__invoke', 'handles_message', 'message:App\\Message\\SendReceipt'], $edges);
        self::assertContains(['symbol:App\\Controller\\HomeController::index', 'dispatches_message', 'message:App\\Message\\SendReceipt'], $edges);

        // Broken custom Twig tag does not abort graph construction.
        self::assertTrue($graph['nodes']['template:custom_tag.html.twig']['parse_incomplete']);
    }

    public function testBuilderSupportsNonHttpSymfonyAppsWithoutRoutesOrTemplates(): void
    {
        $this->writeApplicationSources(withTemplates: false);
        $graph = (new SymfonyGraphBuilder())->build(
            $this->root,
            $this->sampleContainerReference(),
            routes: null,
            events: $this->sampleEvents(),
            messenger: $this->sampleMessenger(),
        );
        self::assertFalse($graph['sources']['router']);
        self::assertFalse($graph['sources']['twig_ast']);
        self::assertTrue($graph['sources']['container']);
        self::assertTrue($graph['sources']['messenger']);
        self::assertArrayHasKey('message:App\\Message\\SendReceipt', $graph['nodes']);
        self::assertArrayHasKey('command:app:sync', $graph['nodes']);
    }

    public function testGraphQueriesTraverseNeighborsImpactSearchAndMatchAcrossCliAndMate(): void
    {
        $this->writePreparedGraphProject();

        // 1. Summary through CLI and Mate.
        $tester = new CommandTester((new Application($this->operations))->find('graph'));
        self::assertSame(0, $tester->execute([
            'action' => 'summary',
            '--project-root' => $this->root,
            '--format' => 'json',
        ]));
        $summaryCli = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('completed', $summaryCli['status']);
        self::assertGreaterThan(0, $summaryCli['data']['total_nodes']);
        self::assertGreaterThan(0, $summaryCli['data']['total_edges']);

        $mate = new Capabilities($this->operations, $this->root);
        self::assertSame($summaryCli, ResponseEncoder::decode($mate->graph('summary'))['untrusted_data']);

        // 2. Multi-hop forward neighbors: route:app_home -> controller -> home.html.twig -> base.html.twig + route:app_checkout.
        $neighbors = $this->operations->run('graph', [
            'project_root' => $this->root,
            'action' => 'neighbors',
            'query' => 'route:app_home',
            'direction' => 'out',
            'depth' => 3,
        ]);
        self::assertSame('completed', $neighbors['status']);
        $nodeIds = array_column($neighbors['data']['nodes'], 'id');
        self::assertContains('symbol:App\\Controller\\HomeController::index', $nodeIds);
        self::assertContains('template:home.html.twig', $nodeIds);
        self::assertContains('template:base.html.twig', $nodeIds);
        self::assertContains('route:app_checkout', $nodeIds);

        // 3. Incoming blast-radius impact on base.html.twig traces back to home.html.twig -> HomeController::index -> route:app_home.
        $tplImpact = $this->operations->run('graph', [
            'project_root' => $this->root,
            'action' => 'impact',
            'query' => 'template:base.html.twig',
            'depth' => 3,
        ]);
        self::assertSame('completed', $tplImpact['status']);
        $tplImpactIds = array_column($tplImpact['data']['nodes'], 'id');
        self::assertContains('template:home.html.twig', $tplImpactIds);
        self::assertContains('symbol:App\\Controller\\HomeController::index', $tplImpactIds);
        self::assertContains('route:app_home', $tplImpactIds);

        // 4. Incoming blast-radius impact on symbol:App\LocalGateway walks implemented_by -> aliases -> injects -> Consumer.
        $diImpact = $this->operations->run('graph', [
            'project_root' => $this->root,
            'action' => 'impact',
            'query' => 'symbol:App\\LocalGateway',
            'depth' => 3,
        ]);
        self::assertSame('completed', $diImpact['status']);
        $diImpactIds = array_column($diImpact['data']['nodes'], 'id');
        self::assertContains('service:App\\LocalGateway', $diImpactIds);
        self::assertContains('service:App\\Contract', $diImpactIds);
        self::assertContains('service:App\\Consumer', $diImpactIds);

        // 5. Search by kind.
        $routes = $this->operations->run('graph', [
            'project_root' => $this->root,
            'action' => 'search',
            'kind' => 'route',
        ]);
        self::assertSame('completed', $routes['status']);
        self::assertContains('route:app_home', array_column($routes['data']['nodes'], 'id'));
        self::assertContains('route:app_checkout', array_column($routes['data']['nodes'], 'id'));

        // 6. Node lookup parity between CLI and Mate.
        self::assertSame(0, $tester->execute([
            'action' => 'node',
            'query' => 'route:app_home',
            '--project-root' => $this->root,
            '--format' => 'json',
        ]));
        $nodeCli = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($nodeCli, ResponseEncoder::decode($mate->graph('node', 'route:app_home'))['untrusted_data']);
    }

    public function testGraphFailsClosedWhenTemplateChangesOrPreparationIsMissing(): void
    {
        $this->writePreparedGraphProject();
        file_put_contents($this->root.'/vendor/autoload.php', '<?php file_put_contents(__DIR__."/autoload-canary", "loaded");');

        // Modifying a tracked template invalidates the prepared graph.
        file_put_contents($this->root.'/templates/home.html.twig', "{% extends 'base.html.twig' %}\n<!-- edited -->\n");
        $tester = new CommandTester((new Application($this->operations))->find('graph'));
        self::assertSame(2, $tester->execute([
            'action' => 'summary',
            '--project-root' => $this->root,
            '--format' => 'json',
        ]));
        $stale = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('incomplete', $stale['status']);
        self::assertFalse($stale['data']['complete']);
        self::assertFileDoesNotExist($this->root.'/vendor/autoload-canary');

        // Invalid action/arguments return failed invalid_input (exit 1).
        self::assertSame(1, $tester->execute([
            'action' => 'invalid',
            '--project-root' => $this->root,
            '--format' => 'json',
        ]));
        self::assertSame('invalid_input', json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['error']['type']);
    }

    private function writeApplicationSources(bool $withTemplates = true): void
    {
        $files = [
            'composer.json' => json_encode([
                'name' => 'fixture/graph-app',
                'autoload' => ['psr-4' => ['App\\' => 'src/']],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
            'composer.lock' => "{}\n",
            'bin/console' => "<?php // fixture\n",
            'config/services.yaml' => "services: {}\n",
            'mago.toml' => "extends = [\".symple/mago/config.toml\"]\n",
            'src/Contract.php' => "<?php\nnamespace App;\ninterface Contract {}\n",
            'src/LocalGateway.php' => "<?php\nnamespace App;\nfinal class LocalGateway implements Contract {}\n",
            'src/Consumer.php' => "<?php\nnamespace App;\nfinal class Consumer { public function __construct(private Contract \$gw) {} }\n",
            'src/Message/SendReceipt.php' => "<?php\nnamespace App\\Message;\nfinal class SendReceipt {}\n",
            'src/Command/SyncCommand.php' => "<?php\nnamespace App\\Command;\nuse Symfony\\Component\\Console\\Attribute\\AsCommand;\n#[AsCommand(name: 'app:sync')]\nfinal class SyncCommand {}\n",
            'src/Controller/HomeController.php' => <<<'PHP'
<?php
namespace App\Controller;

use App\Message\SendReceipt;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController
{
    #[Route('/', name: 'app_home')]
    public function index(object $messageBus): string
    {
        $messageBus->dispatch(new SendReceipt());
        $url = $this->generateUrl('app_checkout');
        return $this->render('home.html.twig', ['url' => $url]);
    }
}
PHP,
            'vendor/autoload.php' => "<?php // fixture autoload\n",
            'vendor/composer/installed.json' => json_encode(['packages' => [
                ['name' => 'carthage-software/mago', 'version' => '1.61.0'],
                ['name' => 'byte-kitsune/mago-symfony-wiring', 'version' => '1.3.1'],
            ]], JSON_THROW_ON_ERROR),
            'vendor/carthage-software/mago/composer/src/Sdk/Worker.php' => "<?php // sdk\n",
            'vendor/byte-kitsune/mago-symfony-wiring/src/Extension.php' => "<?php // wiring\n",
            'vendor/byte-kitsune/mago-symfony-wiring/bin/create-container-reference.php' => "<?php // exporter\n",
        ];

        if ($withTemplates) {
            $files['templates/base.html.twig'] = "<html>{% block body %}{% endblock %}</html>\n";
            $files['templates/partials/nav.html.twig'] = "<nav>nav</nav>\n";
            $files['templates/home.html.twig'] = "{% extends 'base.html.twig' %}\n{% block body %}{% include 'partials/nav.html.twig' %}<a href=\"{{ path('app_checkout') }}\">Go</a>{% endblock %}\n";
            $files['templates/custom_tag.html.twig'] = "{% unknown_custom_tag foo %}\n";
        }

        foreach ($files as $relative => $content) {
            $path = $this->root.'/'.$relative;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $content);
        }
    }

    private function writePreparedGraphProject(): void
    {
        $this->writeApplicationSources();
        foreach (SymfonyPreparation::configurationFiles() as $relative => $content) {
            $path = $this->root.'/'.$relative;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $content);
        }
        $paths = PreparationSnapshot::pathsFor();
        file_put_contents($this->root.'/'.$paths['config'], PreparationSnapshot::activeConfig());

        $container = $this->sampleContainerReference();
        $referenceBytes = json_encode($container, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        file_put_contents($this->root.'/'.$paths['reference'], $referenceBytes);

        $graphBytes = PreparationSnapshot::json((new SymfonyGraphBuilder())->build(
            $this->root,
            $container,
            $this->sampleRoutes(),
            $this->sampleEvents(),
            $this->sampleMessenger(),
        ));
        file_put_contents($this->root.'/'.$paths['graph'], $graphBytes);

        $snapshot = (new PreparationSnapshot())->snapshot($this->root, 'vendor');
        $manifest = [
            'schema' => 1,
            'state' => 'ready',
            'enabled' => true,
            'preparation_id' => str_repeat('c', 32),
            'prepared_at' => '2026-01-01T00:00:00+00:00',
            'environment' => 'dev',
            'debug' => true,
            'vendor_directory' => 'vendor',
            'php_version' => PHP_VERSION,
            'dependencies' => SymfonyPreparation::REQUIREMENTS,
            'reference_sha256' => hash('sha256', $referenceBytes),
            'graph_sha256' => hash('sha256', $graphBytes),
            'inputs_sha256' => $snapshot['sha256'],
            'input_files' => $snapshot['files'],
        ];
        file_put_contents($this->root.'/'.$paths['manifest'], PreparationSnapshot::json($manifest));
    }

    /** @return array<string, mixed> */
    private function sampleContainerReference(): array
    {
        return [
            'schema_version' => '3',
            'environment' => 'dev',
            'scope' => 'compiled_container_autowiring',
            'definitions' => [
                'App\\Consumer' => ['class' => 'App\\Consumer', 'arguments' => ['App\\Contract'], 'tags' => []],
                'App\\LocalGateway' => ['class' => 'App\\LocalGateway', 'arguments' => [], 'tags' => []],
                'App\\Command\\SyncCommand' => [
                    'class' => 'App\\Command\\SyncCommand',
                    'arguments' => [],
                    'tags' => ['console.command' => [['command' => 'app:sync']]],
                ],
            ],
            'aliases' => [
                'App\\Contract' => 'App\\LocalGateway',
            ],
            'source_sha256' => str_repeat('a', 64),
        ];
    }

    /** @return array<string, mixed> */
    private function sampleRoutes(): array
    {
        return [
            'app_home' => [
                'path' => '/',
                'method' => 'GET',
                'host' => 'ANY',
                'scheme' => 'ANY',
                'defaults' => ['_controller' => 'App\\Controller\\HomeController::index'],
            ],
            'app_checkout' => [
                'path' => '/checkout',
                'method' => 'GET|POST',
                'host' => 'ANY',
                'scheme' => 'ANY',
                'defaults' => ['_controller' => 'App\\Controller\\CheckoutController::show'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function sampleEvents(): array
    {
        return [
            'kernel.request' => [
                ['type' => 'function', 'name' => 'onRequest', 'class' => 'App\\EventListener\\AuditListener', 'priority' => 10],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function sampleMessenger(): array
    {
        return [
            'messenger.bus.default' => [
                'messages' => [
                    'App\\Message\\SendReceipt' => [
                        ['handler' => 'App\\Handler\\SendReceiptHandler::__invoke'],
                    ],
                ],
            ],
        ];
    }
}
