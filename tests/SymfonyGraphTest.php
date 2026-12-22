<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\SymfonyGraphBuilder;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
use Minspec\Symple\Tests\Support\SurfaceDriver;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;

final class SymfonyGraphTest extends TestCase
{
    private TempWorkspace $workspace;
    private SurfaceDriver $driver;

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('symple-graph');
        $this->driver = new SurfaceDriver($this->workspace->root);
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public function testPartialApplicationsPreserveArgumentPositionsInSymfonyCalls(): void
    {
        $this->workspace->write('src/Controller/OrderController.php', <<<'PHP'
<?php
namespace App\Controller;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
final class OrderController extends AbstractController
{
    public function prepare(TranslatorInterface $translator, EventDispatcherInterface $events): void
    {
        $translate = $translator->trans('confirmed', ?, 'orders');
        $notify = $events->dispatch(?, 'order.confirmed');
        $url = ['id' => 7] |> $this->generateUrl('order_show', ?);
        $form = $this->createForm(?, 'initial data');
        $render = $this->render(...);
    }
}
PHP);
        $graph = (new SymfonyGraphBuilder())->build($this->workspace->root, $this->sampleContainerReference());
        self::assertTrue($graph['graph_complete']);
        $targets = array_column($graph['edges'], 'to');
        self::assertContains('translation:orders:confirmed', $targets);
        self::assertNotContains('translation:messages:confirmed', $targets);
        self::assertContains('event:order.confirmed', $targets);
        self::assertContains('route:order_show', $targets);
        self::assertNotContains('form:initial data', $targets);
    }

    public function testBuilderExtractsMultiLayerGraphAndSupportsNonHttpApps(): void
    {
        $this->writeApplicationSources();
        $graph = (new SymfonyGraphBuilder())->build(
            $this->workspace->root,
            $this->sampleContainerReference(),
            $this->sampleRoutes(),
            $this->sampleEvents(),
            $this->sampleMessenger(),
            $this->sampleTwigDebug(),
        );

        self::assertSame('1', $graph['schema_version']);
        foreach (['container', 'router', 'event_dispatcher', 'messenger', 'php_ast', 'twig_ast'] as $src) {
            self::assertTrue($graph['sources'][$src] ?? false, $src);
        }

        $edges = array_map(static fn (array $e): array => [$e['from'], $e['kind'], $e['to']], $graph['edges']);
        foreach ([
            ['service:App\\Contract', 'aliases', 'service:App\\LocalGateway'],
            ['service:App\\Consumer', 'injects', 'service:App\\Contract'],
            ['service:App\\LocalGateway', 'implemented_by', 'symbol:App\\LocalGateway'],
            ['symbol:App\\LocalGateway', 'implements', 'symbol:App\\Contract'],
            ['route:app_home', 'handled_by', 'symbol:App\\Controller\\HomeController::index'],
            ['symbol:App\\Controller\\HomeController::index', 'declares_route', 'route:app_home'],
            ['symbol:App\\Controller\\HomeController::index', 'renders', 'template:home.html.twig'],
            ['symbol:App\\Controller\\HomeController::index', 'references_route', 'route:app_checkout'],
            ['template:home.html.twig', 'extends', 'template:base.html.twig'],
            ['template:home.html.twig', 'extends', 'template:ajax.html.twig'],
            ['template:home.html.twig', 'includes', 'template:partials/nav.html.twig'],
            ['template:home.html.twig', 'includes', 'template:partials/fallback_nav.html.twig'],
            ['template:home.html.twig', 'uses_template', 'template:blocks.html.twig'],
            ['template:home.html.twig', 'uses_form_theme', 'template:bootstrap_5_layout.html.twig'],
            ['template:home.html.twig', 'references_route', 'route:app_checkout'],
            ['template:home.html.twig', 'references_route', 'route:app_inside_trans'],
            ['template:@Admin/dashboard.html.twig', 'extends', 'template:base.html.twig'],
            ['symbol:App\\EventListener\\AuditListener::onRequest', 'listens_to', 'event:kernel.request'],
            ['command:app:sync', 'handled_by', 'symbol:App\\Command\\SyncCommand'],
            ['symbol:App\\Handler\\SendReceiptHandler::__invoke', 'handles_message', 'message:App\\Message\\SendReceipt'],
            ['symbol:App\\Controller\\HomeController::index', 'dispatches_message', 'message:App\\Message\\SendReceipt'],
            ['route:app_invokable', 'handled_by', 'symbol:App\\Controller\\InvokableController'],
            ['symbol:App\\Controller\\InvokableController', 'invokes', 'symbol:App\\Controller\\InvokableController::__invoke'],
            ['symbol:App\\Controller\\InvokableController::__invoke', 'renders', 'template:invokable.html.twig'],
            ['symbol:App\\Controller\\AdminController::users', 'declares_route', 'route:admin_users'],
            ['symbol:App\\Controller\\AdminController::users', 'has_attribute', 'attribute:Symfony\\Component\\Security\\Http\\Attribute\\IsGranted'],
            ['symbol:App\\Controller\\HomeController', 'uses_trait', 'symbol:App\\Controller\\AuditTrait'],
            ['symbol:App\\Controller\\HomeController::index', 'calls', 'symbol:App\\Contract::fee'],
            ['symbol:App\\Contract::fee', 'implemented_by', 'symbol:App\\LocalGateway::fee'],
            ['symbol:App\\Controller\\HomeController::afterAnonymous', 'dispatches_event', 'event:App\\Event\\OrderPlaced'],
        ] as $expectedEdge) {
            self::assertContains($expectedEdge, $edges);
        }

        self::assertFalse($graph['graph_complete']);
        self::assertTrue($graph['nodes']['template:custom_tag.html.twig']['parse_incomplete']);
        self::assertArrayHasKey('symbol:App\\Controller\\HomeController::afterAnonymous', $graph['nodes']);
        self::assertArrayNotHasKey('route:admin_', $graph['nodes']);
        self::assertArrayNotHasKey('route:phantom_token', $graph['nodes']);
        self::assertArrayNotHasKey('template:phantom_markdown', $graph['nodes']);

        $dynamicKinds = array_map(static fn (array $d): array => [$d['from'], $d['kind']], $graph['dynamic_edges']);
        self::assertContains(['symbol:App\\Controller\\HomeController::afterAnonymous', 'renders'], $dynamicKinds);
        self::assertContains(['template:home.html.twig', 'includes'], $dynamicKinds);
        self::assertSame('config/routes.yaml', $graph['nodes']['route:app_checkout']['config_file']);
        self::assertSame('config/services.yaml', $graph['nodes']['service:App\\Contract']['config_file']);

        // Non-HTTP console/worker app without routes or templates builds cleanly.
        $nonHttp = TempWorkspace::create('symple-nonhttp');
        try {
            $this->writeApplicationSources(withTemplates: false, target: $nonHttp);
            $cliGraph = (new SymfonyGraphBuilder())->build($nonHttp->root, $this->sampleContainerReference(), null, $this->sampleEvents(), $this->sampleMessenger());
            self::assertFalse($cliGraph['sources']['router']);
            self::assertFalse($cliGraph['sources']['twig_ast']);
            self::assertArrayHasKey('message:App\\Message\\SendReceipt', $cliGraph['nodes']);
            self::assertArrayHasKey('command:app:sync', $cliGraph['nodes']);
        } finally {
            $nonHttp->cleanup();
        }
    }

    public function testGraphQueriesTraverseNeighborsImpactSearchAndMatchAcrossCliAndMate(): void
    {
        $this->writePreparedGraphProject();

        $summary = $this->driver->assertCliMateParity('graph', ['action' => 'summary'], 'graph', ['action' => 'summary'], expectedExitCode: 0)['cli']['data'];
        self::assertGreaterThan(0, $summary['total_nodes']);
        self::assertGreaterThan(0, $summary['total_edges']);

        $neighbors = $this->driver->run('graph', ['action' => 'neighbors', 'query' => 'route:app_home', 'direction' => 'out', 'depth' => 3])['data'];
        $neighborIds = array_column($neighbors['nodes'], 'id');
        foreach (['symbol:App\\Controller\\HomeController::index', 'template:home.html.twig', 'template:base.html.twig', 'route:app_checkout'] as $id) {
            self::assertContains($id, $neighborIds);
        }

        $tplImpactIds = array_column($this->driver->run('graph', ['action' => 'impact', 'query' => 'template:base.html.twig', 'depth' => 3])['data']['nodes'], 'id');
        foreach (['template:home.html.twig', 'symbol:App\\Controller\\HomeController::index', 'route:app_home'] as $id) {
            self::assertContains($id, $tplImpactIds);
        }

        $diImpactIds = array_column($this->driver->run('graph', ['action' => 'impact', 'query' => 'symbol:App\\LocalGateway', 'depth' => 3])['data']['nodes'], 'id');
        foreach (['service:App\\LocalGateway', 'service:App\\Contract', 'service:App\\Consumer'] as $id) {
            self::assertContains($id, $diImpactIds);
        }

        $routes = array_column($this->driver->run('graph', ['action' => 'search', 'kind' => 'route'])['data']['nodes'], 'id');
        self::assertContains('route:app_home', $routes);
        self::assertContains('route:app_checkout', $routes);

        $attrImpact = $this->driver->run('graph', ['action' => 'impact', 'query' => 'attribute:Symfony\\Component\\Security\\Http\\Attribute\\IsGranted', 'depth' => 1])['data'];
        self::assertContains('symbol:App\\Controller\\AdminController::users', array_column($attrImpact['nodes'], 'id'));
        self::assertFalse($attrImpact['graph_complete']);

        $invIds = array_column($this->driver->run('graph', ['action' => 'neighbors', 'query' => 'route:app_invokable', 'direction' => 'out', 'depth' => 3])['data']['nodes'], 'id');
        self::assertContains('template:invokable.html.twig', $invIds);

        $this->driver->assertCliMateParity('graph', ['action' => 'node', 'query' => 'route:app_home'], 'graph', ['action' => 'node', 'query' => 'route:app_home'], expectedExitCode: 0);
    }

    public function testGraphExtractsDomainLayersLiveDocsAndBrowserCorrelation(): void
    {
        $this->writeApplicationSources();
        $this->workspace->writeFiles([
            'src/Entity/Customer.php' => "<?php\nnamespace App\\Entity;\nuse Doctrine\\ORM\\Mapping as ORM;\n#[ORM\\Entity]\n#[ORM\\Table(name: 'customers')]\nfinal class Customer {}\n",
            'src/Entity/Order.php' => "<?php\nnamespace App\\Entity;\nuse Doctrine\\ORM\\Mapping as ORM;\n#[ORM\\Entity(repositoryClass: \\App\\Repository\\OrderRepository::class)]\n#[ORM\\Table(name: 'orders')]\nfinal class Order { #[ORM\\ManyToOne(targetEntity: Customer::class, inversedBy: 'orders')] private ?Customer \$c = null; }\n",
            'src/Form/OrderType.php' => "<?php\nnamespace App\\Form;\nuse App\\Entity\\Order;\nuse Symfony\\Component\\Form\\AbstractType;\nfinal class OrderType extends AbstractType { public function configureOptions(object \$r): void { \$r->setDefaults(['data_class' => Order::class]); } }\n",
            'src/Twig/Components/OrderBadge.php' => "<?php\nnamespace App\\Twig\\Components;\nuse Symfony\\Component\\DependencyInjection\\Attribute\\Autowire;\nuse Symfony\\UX\\TwigComponent\\Attribute\\AsTwigComponent;\n#[AsTwigComponent(name: 'OrderBadge', template: 'components/order_badge.html.twig')]\nfinal class OrderBadge { public function __construct(#[Autowire(param: 'app.currency')] private string \$c) {} }\n",
            'templates/components/order_badge.html.twig' => '<span>{{ currency }}</span>',
            'templates/home.html.twig' => str_replace('{% endblock %}', "    {{ component('OrderBadge') }}\n{% endblock %}", (string) file_get_contents($this->workspace->path('templates/home.html.twig'))),
            'config/packages/messenger.yaml' => "parameters:\n    app.currency: USD\nframework:\n    messenger:\n        routing:\n            App\\Message\\OrderPlaced: async\n",
            'docs/CHECKOUT.md' => "# Checkout\n\n## Order Lifecycle\n\nRoute `route:app_home` renders `template:home.html.twig` and persists `entity:App\\Entity\\Order`.\n",
        ]);
        $fixture = new PreparedWorkspaceFixture($this->workspace->root);
        $fixture->publishPrepared(
            container: $this->sampleContainerReference(),
            routes: $this->sampleRoutes(),
            events: $this->sampleEvents(),
            messenger: $this->sampleMessenger(),
            twigDebug: $this->sampleTwigDebug(),
            preparationId: str_repeat('c', 32),
        );

        $order = $this->driver->run('graph', ['action' => 'node', 'query' => 'entity:App\\Entity\\Order'])['data'];
        self::assertSame('orders', $order['node']['table']);
        self::assertSame('App\\Repository\\OrderRepository', $order['node']['repository']);
        self::assertContains('relates_to', array_column($order['outgoing'], 'kind'));
        self::assertSame('docs/CHECKOUT.md', $order['doc_references'][0]['file']);

        self::assertContains('symbol:App\\Controller\\AdminController::users', array_column($this->driver->run('graph', ['action' => 'node', 'query' => 'permission:ROLE_ADMIN'])['data']['incoming'], 'from'));
        self::assertContains('binds_entity', array_column($this->driver->run('graph', ['action' => 'node', 'query' => 'form:App\\Form\\OrderType'])['data']['outgoing'], 'kind'));
        self::assertContains('template:home.html.twig', array_column($this->driver->run('graph', ['action' => 'impact', 'query' => 'component:OrderBadge', 'depth' => 3])['data']['nodes'], 'id'));
        self::assertContains('defines_parameter', array_column($this->driver->run('graph', ['action' => 'node', 'query' => 'parameter:app.currency'])['data']['incoming'], 'kind'));

        // Editing Markdown updates live doc_references WITHOUT invalidating preparation.
        $this->workspace->write('docs/CHECKOUT.md', "# Checkout\n\n## Updated Section\n\nStill uses `route:app_home`.\n");
        self::assertSame('updated-section', $this->driver->run('graph', ['action' => 'node', 'query' => 'route:app_home'])['data']['doc_references'][0]['slug']);

        // Browser diagnostics correlates HTTP response with compiled semantic route/handler.
        $fixture->writeBrowserDiagnostics([[
            'requestId' => 1, 'method' => 'GET', 'url' => 'http://127.0.0.1:8000/', 'turboFrame' => null, 'token' => 'abc123', 'status' => 200,
        ]]);
        $browser = $this->driver->run('browser-diagnostics')['data']['responses'][0];
        self::assertSame('route:app_home', $browser['semanticNode']);
        self::assertSame('symbol:App\\Controller\\HomeController::index', $browser['handlerSymbol']);
    }

    public function testBrowserPathsFollowBrowserUrlRulesAndRequireHttp(): void
    {
        $this->writePreparedGraphProject();
        $urls = ['https://example.org', 'https://example.org/cart/%2e%2e/?q=1', 'file:///', 'https://host:99999/', 'https:/example.org'];
        $capture = [];
        foreach ($urls as $id => $url) {
            $capture[] = ['requestId' => $id, 'method' => 'GET', 'url' => $url, 'turboFrame' => null, 'token' => 'abc'.$id, 'status' => 200];
        }
        (new PreparedWorkspaceFixture($this->workspace->root))->writeBrowserDiagnostics($capture);
        $responses = $this->driver->run('browser-diagnostics')['data']['responses'];

        self::assertSame($urls, array_column($responses, 'url'));
        self::assertSame(['/', '/'], array_column($responses, 'requestPath'));
        self::assertSame(['route:app_home', 'route:app_home'], array_column($responses, 'semanticNode'));
    }

    public function testGraphAndIntelligenceRejectMissingOrInconsistentCompletenessMetadata(): void
    {
        $fixture = new PreparedWorkspaceFixture($this->workspace->root);
        $graph = $fixture->writeBaseSkeleton()->publishPrepared();
        foreach (['graph_complete', 'incomplete_files', 'dynamic_edges', 'sources'] as $field) {
            $incomplete = $graph;
            unset($incomplete[$field]);
            $fixture->publishPrepared(explicitGraphData: $incomplete);
            self::assertSame('incomplete', $this->driver->run('graph')['status'], $field);
            self::assertSame('incomplete', $this->driver->run('intel')['status'], $field);
        }

        $graph['incomplete_files'][] = ['file' => 'src/Broken.php', 'kind' => 'php_ast', 'reason' => 'Syntax error'];
        $fixture->publishPrepared(explicitGraphData: $graph);
        self::assertSame('incomplete', $this->driver->run('graph')['status']);
        $graph['graph_complete'] = false;
        $fixture->publishPrepared(explicitGraphData: $graph);
        $partial = $this->driver->run('graph');
        self::assertSame('completed', $partial['status']);
        self::assertFalse($partial['data']['graph_complete']);
        self::assertSame($graph['incomplete_files'], $partial['data']['incomplete_files']);
    }

    public function testGraphFailsClosedOnStaleTemplateInvalidArgumentsAndTruncatesConsistently(): void
    {
        $this->writePreparedGraphProject();

        // 1. Negative depth and bad limits rejected across Operations, CLI, and Mate.
        self::assertSame('invalid_input', $this->driver->run('graph', ['action' => 'neighbors', 'query' => 'route:app_home', 'depth' => -1])['error']['type'] ?? null);
        [$negCode, $negCli] = $this->driver->cli('graph', ['action' => 'neighbors', 'query' => 'route:app_home', '--depth' => '-1']);
        self::assertSame(1, $negCode);
        self::assertSame('invalid_input', $negCli['error']['type'] ?? null);
        self::assertSame('invalid_input', $this->driver->mate('graph', ['action' => 'neighbors', 'query' => 'route:app_home', 'depth' => -1])['error']['type'] ?? null);
        self::assertSame(3, $this->driver->mate('graph', ['action' => 'impact', 'query' => 'template:base.html.twig', 'depth' => 0])['data']['depth']);

        foreach ([0, -1, 201] as $badLimit) {
            self::assertSame('invalid_input', $this->driver->mate('graph', ['action' => 'neighbors', 'query' => 'route:app_home', 'limit' => $badLimit])['error']['type'] ?? null);
        }

        $truncated = $this->driver->assertCliMateParity(
            'graph',
            ['action' => 'neighbors', 'query' => 'route:app_home', '--direction' => 'out', '--depth' => '3', '--limit' => '2'],
            'graph',
            ['action' => 'neighbors', 'query' => 'route:app_home', 'direction' => 'out', 'depth' => 3, 'limit' => 2],
            expectedExitCode: 0,
        )['cli']['data'];
        self::assertTrue($truncated['truncated']);
        self::assertCount(2, $truncated['nodes']);

        // 2. Modifying a tracked template invalidates preparation without touching vendor/autoload.php.
        $this->workspace->write('vendor/autoload.php', '<?php file_put_contents(__DIR__."/autoload-canary", "loaded");');
        $this->workspace->write('templates/home.html.twig', "{% extends 'base.html.twig' %}\n<!-- edited -->\n");
        [$staleCode, $stale] = $this->driver->cli('graph', ['action' => 'summary']);
        self::assertSame(2, $staleCode);
        self::assertSame('incomplete', $stale['status']);
        self::assertFileDoesNotExist($this->workspace->path('vendor/autoload-canary'));

        [$badCode, $bad] = $this->driver->cli('graph', ['action' => 'invalid']);
        self::assertSame(1, $badCode);
        self::assertSame('invalid_input', $bad['error']['type'] ?? null);
    }

    private function writeApplicationSources(bool $withTemplates = true, ?TempWorkspace $target = null): void
    {
        $ws = $target ?? $this->workspace;
        (new PreparedWorkspaceFixture($ws->root))->writeBaseSkeleton('fixture/graph-app');
        $files = [
            'config/services.yaml' => "services:\n    App\\Contract:\n        alias: App\\LocalGateway\n",
            'config/routes.yaml' => "app_checkout:\n    path: /checkout\n    controller: App\\Controller\\CheckoutController::show\n",
            'src/Contract.php' => "<?php\nnamespace App;\ninterface Contract { public function fee(): int; }\n",
            'src/LocalGateway.php' => "<?php\nnamespace App;\nfinal class LocalGateway implements Contract { public function fee(): int { return 3; } }\n",
            'src/Consumer.php' => "<?php\nnamespace App;\nfinal class Consumer { public function __construct(private Contract \$gw) {} }\n",
            'src/Event/OrderPlaced.php' => "<?php\nnamespace App\\Event;\nfinal class OrderPlaced {}\n",
            'src/Message/SendReceipt.php' => "<?php\nnamespace App\\Message;\nfinal class SendReceipt {}\n",
            'src/Command/SyncCommand.php' => "<?php\nnamespace App\\Command;\nuse Symfony\\Component\\Console\\Attribute\\AsCommand;\n#[AsCommand(name: 'app:sync')]\nfinal class SyncCommand {}\n",
            'src/Service/TokenGenerator.php' => "<?php\nnamespace App\\Service;\nfinal class TokenGenerator { public function generate(string \$k): string { return \$k; } }\n",
            'src/Service/MarkdownRenderer.php' => "<?php\nnamespace App\\Service;\nfinal class MarkdownRenderer { public function render(string \$m): string { return \$m; } }\n",
            'src/Controller/AuditTrait.php' => "<?php\nnamespace App\\Controller;\ntrait AuditTrait {}\n",
            'src/Controller/InvokableController.php' => "<?php\nnamespace App\\Controller;\nuse Symfony\\Bundle\\FrameworkBundle\\Controller\\AbstractController;\nuse Symfony\\Component\\Routing\\Attribute\\Route;\n#[Route('/invokable', name: 'app_invokable')]\nfinal class InvokableController extends AbstractController { public function __invoke(): string { return \$this->render('invokable.html.twig'); } }\n",
            'src/Controller/AdminController.php' => "<?php\nnamespace App\\Controller;\nuse Symfony\\Component\\Routing\\Attribute\\Route;\nuse Symfony\\Component\\Security\\Http\\Attribute\\IsGranted;\n#[Route('/admin', name: 'admin_')]\nfinal class AdminController { #[Route('/users', name: 'users')] #[IsGranted('ROLE_ADMIN')] public function users(): string { return 'ok'; } }\n",
            'src/Controller/HomeController.php' => <<<'PHP'
<?php
namespace App\Controller;
use App\Contract;
use App\Event\OrderPlaced;
use App\Message\SendReceipt;
use App\Service\MarkdownRenderer;
use App\Service\TokenGenerator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
final class HomeController
{
    use AuditTrait;
    public function __construct(private Contract $gateway, private TokenGenerator $tokens, private MarkdownRenderer $markdown) {}
    #[Route('/', name: 'app_home')]
    public function index(MessageBusInterface $messageBus): string
    {
        $this->gateway->fee();
        $this->tokens->generate('phantom_token');
        $this->markdown->render('phantom_markdown');
        $helper = new class { public function noop(): void {} };
        $helper->noop();
        $messageBus->dispatch(new SendReceipt());
        $url = $this->generateUrl('app_checkout');
        return $this->render('home.html.twig', ['url' => $url]);
    }
    public function afterAnonymous(EventDispatcherInterface $dispatcher, string $dynamicView): string
    {
        $event = new OrderPlaced();
        $dispatcher->dispatch($event);
        return $this->render($dynamicView);
    }
}
PHP,
        ];
        if ($withTemplates) {
            $files += [
                'templates/base.html.twig' => "<html>{% block body %}{% endblock %}</html>\n",
                'templates/ajax.html.twig' => "<div>{% block body %}{% endblock %}</div>\n",
                'templates/blocks.html.twig' => "{% block shared %}{% endblock %}\n",
                'templates/invokable.html.twig' => "<p>invokable</p>\n",
                'templates/partials/nav.html.twig' => "<nav>nav</nav>\n",
                'templates/partials/fallback_nav.html.twig' => "<nav>fallback</nav>\n",
                'templates/home.html.twig' => "{% extends is_ajax ? 'ajax.html.twig' : 'base.html.twig' %}\n{% use 'blocks.html.twig' %}\n{% trans_default_domain 'messages' %}\n{% form_theme form 'bootstrap_5_layout.html.twig' %}\n{% block body %}\n    {% trans %}Hello <a href=\"{{ path('app_inside_trans') }}\">link</a>{% endtrans %}\n    {% include ['partials/nav.html.twig', 'partials/fallback_nav.html.twig'] %}\n    {% include dynamic_partial %}\n    <a href=\"{{ path('app_checkout') }}\">Go</a>\n{% endblock %}\n",
                'templates/custom_tag.html.twig' => "{% unknown_custom_tag foo %}\n",
                'admin_templates/dashboard.html.twig' => "{% extends 'base.html.twig' %}\n",
            ];
        }
        $ws->writeFiles($files);
    }

    private function writePreparedGraphProject(): void
    {
        $this->writeApplicationSources();
        (new PreparedWorkspaceFixture($this->workspace->root))->publishPrepared(
            container: $this->sampleContainerReference(),
            routes: $this->sampleRoutes(),
            events: $this->sampleEvents(),
            messenger: $this->sampleMessenger(),
            twigDebug: $this->sampleTwigDebug(),
            preparationId: str_repeat('c', 32),
            preparedAt: '2026-01-01T00:00:00+00:00',
        );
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
                'App\\Command\\SyncCommand' => ['class' => 'App\\Command\\SyncCommand', 'arguments' => [], 'tags' => ['console.command' => [['command' => 'app:sync']]]],
            ],
            'aliases' => ['App\\Contract' => 'App\\LocalGateway'],
            'source_sha256' => str_repeat('a', 64),
        ];
    }

    /** @return array<string, mixed> */
    private function sampleRoutes(): array
    {
        return [
            'app_home' => ['path' => '/', 'method' => 'GET', 'host' => 'ANY', 'scheme' => 'ANY', 'defaults' => ['_controller' => 'App\\Controller\\HomeController::index']],
            'app_checkout' => ['path' => '/checkout', 'method' => 'GET|POST', 'host' => 'ANY', 'scheme' => 'ANY', 'defaults' => ['_controller' => 'App\\Controller\\CheckoutController::show']],
            'app_invokable' => ['path' => '/invokable', 'method' => 'GET', 'host' => 'ANY', 'scheme' => 'ANY', 'defaults' => ['_controller' => 'App\\Controller\\InvokableController']],
        ];
    }

    /** @return array<string, mixed> */
    private function sampleTwigDebug(): array
    {
        return ['loader_paths' => ['(None)' => ['templates'], '@Admin' => ['admin_templates'], '@Maker' => ['vendor/symfony/maker-bundle/templates']]];
    }

    /** @return array<string, mixed> */
    private function sampleEvents(): array
    {
        return ['kernel.request' => [['type' => 'function', 'name' => 'onRequest', 'class' => 'App\\EventListener\\AuditListener', 'priority' => 10]]];
    }

    /** @return array<string, mixed> */
    private function sampleMessenger(): array
    {
        return ['messenger.bus.default' => ['messages' => ['App\\Message\\SendReceipt' => [['handler' => 'App\\Handler\\SendReceiptHandler::__invoke']]]]];
    }
}
