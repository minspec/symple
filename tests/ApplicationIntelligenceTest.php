<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\ApplicationIntelligence;
use Minspec\Symple\EvolutionLedger;
use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
use Minspec\Symple\Tests\Support\SurfaceDriver;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;

final class ApplicationIntelligenceTest extends TestCase
{
    private TempWorkspace $workspace;
    private SurfaceDriver $driver;

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('symple-intel');
        $this->driver = new SurfaceDriver($this->workspace->root);
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public function testConfiguredExtensionsCannotBeSilentlySkippedOrLeakAcrossOperations(): void
    {
        $settings = ['extensions' => ['Shop\\Rules'], 'disabled-adapters' => ['observer:plane_drift']];
        $this->workspace->writeJson('composer.json', ['extra' => ['symple' => $settings]]);
        $this->workspace->write('templates/cart.html.twig', "{{ path('cart') }}");
        $discovery = $this->driver->assertCliMateParity(
            'intel', ['action' => 'capabilities'], 'intel', ['action' => 'capabilities'], 2,
        )['cli']['data'];
        self::assertSame(['Shop\\Rules'], $discovery['pending_extensions']);
        $edit = ['action' => 'rename-route', 'from' => 'cart', 'to' => 'basket', 'apply' => true];
        $blocked = $this->driver->run('refactor', $edit);
        self::assertStringContainsString('--trust-project-code', $blocked['summary']);
        $missing = $this->driver->run('refactor', $edit + ['trust_project_code' => true]);
        self::assertSame('failed', $missing['status']);
        self::assertSame("{{ path('cart') }}", file_get_contents($this->workspace->root.'/templates/cart.html.twig'));

        unset($settings['extensions']);
        $this->workspace->writeJson('composer.json', ['extra' => ['symple' => $settings]]);
        $active = $this->driver->run('intel', ['action' => 'capabilities'])['data'];
        self::assertNotContains('drift', $active['intel']);
        self::assertNotContains('plane_drift', $active['observers']);
        $calibration = $this->driver->run('intel', ['action' => 'calibrate'])['data'];
        self::assertTrue($calibration['calibrated']);
        self::assertCount(4, $calibration['results']);
        self::assertSame('failed', $this->driver->run('intel', ['action' => 'drift'])['status']);
        $this->workspace->writeJson('composer.json', ['name' => 'shop/app']);
        self::assertSame('completed', $this->driver->run('intel', ['action' => 'drift'])['status']);
    }

    public function testTwentySemanticNodeKindsStaticFactsAndZeroSecretLeakage(): void
    {
        $graph = $this->prepareRichApplication();
        $summary = $this->driver->run('graph', ['action' => 'summary']);
        self::assertSame('completed', $summary['status']);
        $counts = $summary['data']['counts_by_kind'];

        foreach ([
            'service', 'symbol', 'route', 'template', 'event', 'command', 'message', 'attribute',
            'entity', 'permission', 'form', 'component', 'config', 'parameter',
            'translation', 'stimulus', 'workflow', 'firewall', 'env_var', 'test',
        ] as $kind) {
            self::assertGreaterThan(0, $counts[$kind] ?? 0, 'Missing semantic node kind: '.$kind);
        }

        self::assertArrayHasKey('firewall:main', $graph['nodes']);
        self::assertSame(['ROLE_ADMIN'], $graph['nodes']['route:admin_dashboard']['access_control_roles'] ?? null);
        self::assertArrayHasKey('workflow:order_lifecycle', $graph['nodes']);

        $edges = array_map(static fn (array $e): array => [$e['from'], $e['kind'], $e['to']], $graph['edges']);
        self::assertContains(['workflow:order_lifecycle', 'governs_entity', 'entity:App\\Order\\Entity\\Order'], $edges);
        self::assertContains(['route:admin_dashboard', 'governed_by_firewall', 'firewall:main'], $edges);
        self::assertContains(['template:order/checkout.html.twig', 'uses_stimulus', 'stimulus:checkout'], $edges);
        self::assertContains(['template:order/checkout.html.twig', 'uses_translation', 'translation:messages:checkout.submit'], $edges);
        self::assertContains(['symbol:App\\Order\\OrderService', 'uses_env_var', 'env_var:STRIPE_KEY'], $edges);
        self::assertContains(['test:App\\Tests\\OrderCheckoutTest', 'tests_target', 'symbol:App\\Order\\OrderController'], $edges);

        self::assertTrue($graph['nodes']['stimulus:checkout']['synapse'] ?? false);
        self::assertNotEmpty($graph['nodes']['template:order/checkout.html.twig']['csp_inline_styles'] ?? []);
        self::assertSame('place', $graph['nodes']['symbol:App\\Order\\OrderService']['mutated_properties']['lastOrderId'][0]['method'] ?? null);

        self::assertTrue($graph['nodes']['env_var:STRIPE_KEY']['declared_in_env'] ?? false);
        self::assertFalse($graph['nodes']['env_var:MISSING_WEBHOOK_SECRET']['declared_in_env'] ?? true);
        self::assertStringNotContainsString(
            'SUPER_SECRET_DO_NOT_LEAK',
            (string) file_get_contents($this->workspace->path('.symple/mago/symfony-graph.dev.json')),
        );
    }

    public function testBriefingDomainsKeystonesAndAllFourteenAnomalyCategoriesWithWorkerEscalation(): void
    {
        $this->prepareRichApplication(workerMode: false);

        $briefing = $this->driver->run('intel', ['action' => 'briefing']);
        self::assertSame('completed', $briefing['status']);
        self::assertTrue($briefing['data']['complete']);
        self::assertSame('8.3.x-dev', $briefing['data']['ecosystem']['symfony_version']);
        self::assertStringNotContainsString('ai-mate-composer-plugin', implode(' ', $briefing['data']['ecosystem']['advisories']));
        self::assertNotEmpty($briefing['data']['domains']);
        self::assertNotEmpty($briefing['data']['keystones']);

        $domainNames = array_column($this->driver->run('intel', ['action' => 'domains'])['data']['domains'], 'name');
        self::assertContains('Order', $domainNames);
        self::assertContains('Billing', $domainNames);

        $items = $this->driver->run('intel', ['action' => 'anomalies', 'limit' => 200])['data']['anomalies'];
        $categories = array_unique(array_column($items, 'category'));
        foreach ([
            'unprotected_mutating_route',
            'stateful_service_mutation',
            'unhandled_message',
            'dead_event',
            'broken_reference',
            'orphan_surface',
            'untested_keystone',
            'doc_drift',
            'dependency_cycle',
            'leaky_architecture',
            'csp_inline_style',
            'env_var_undeclared',
            'parse_incomplete',
            'domain_boundary_violation',
        ] as $expectedCategory) {
            self::assertContains($expectedCategory, $categories, 'Expected anomaly detector did not fire: '.$expectedCategory);
        }

        $statefulNormal = array_values(array_filter(
            $items,
            static fn (array $a): bool => 'stateful_service_mutation' === $a['category'] && str_contains((string) $a['target'], 'OrderService'),
        ));
        self::assertSame('medium', $statefulNormal[0]['severity'] ?? null);

        $unprotectedTargets = array_column(
            array_filter($items, static fn (array $a): bool => 'unprotected_mutating_route' === $a['category']),
            'target',
        );
        self::assertContains('route:order_submit', $unprotectedTargets);
        self::assertNotContains('route:admin_dashboard', $unprotectedTargets);

        // Enable FrankenPHP worker runtime -> stateful_service_mutation escalates to high.
        $this->prepareRichApplication(workerMode: true);
        $workerAnomalies = $this->driver->run('intel', ['action' => 'anomalies', 'category' => 'stateful_service_mutation'])['data']['anomalies'];
        self::assertSame('high', $workerAnomalies[0]['severity'] ?? null);
    }

    public function testExecutionTracePreFlightSimulationAndExactRequiredTests(): void
    {
        $this->prepareRichApplication();

        $trace = $this->driver->run('intel', ['action' => 'trace', 'query' => 'route:order_submit', 'depth' => 6]);
        self::assertSame('completed', $trace['status']);
        self::assertSame('route:order_submit', $trace['data']['root']['id']);
        $layers = $trace['data']['layers'];
        self::assertContains('firewall:main', array_column($layers['firewall'] ?? [], 'id'));
        self::assertArrayHasKey('template', $layers);
        self::assertArrayHasKey('stimulus', $layers);
        self::assertArrayHasKey('translation', $layers);
        self::assertArrayHasKey('test', $layers);
        self::assertNotEmpty($trace['data']['doc_references']);

        $sim = $this->driver->run('intel', [
            'action' => 'simulate',
            'targets' => 'src/Order/OrderService.php,template:order/checkout.html.twig',
            'depth' => 4,
        ]);
        self::assertSame('completed', $sim['status']);
        self::assertContains('symbol:App\\Order\\OrderService', $sim['data']['seed_nodes']);
        self::assertContains('template:order/checkout.html.twig', $sim['data']['seed_nodes']);
        self::assertContains('tests/OrderCheckoutTest.php', array_column($sim['data']['required_tests'], 'file'));
        self::assertNotEmpty($sim['data']['affected_docs']);
    }

    public function testEvolutionLedgerRecordsDeltasResolvesAnomaliesAndDeduplicates(): void
    {
        $graph1 = $this->prepareRichApplication();
        $intel = new ApplicationIntelligence();
        $ledger = new EvolutionLedger();

        $eco1 = $intel->detectEcosystem($this->workspace->root);
        $anomalies1 = $intel->detectAnomalies($this->workspace->root, '.symple', $graph1, $eco1);
        $sha1 = hash('sha256', PreparationSnapshot::json($graph1));
        self::assertNull($ledger->record($this->workspace->root, '.symple', str_repeat('1', 32), $sha1, $graph1, $eco1, $anomalies1)['delta']);

        // Unknown ledger formats must never become a baseline for the next delta.
        $ledgerPath = $this->workspace->path(PreparationSnapshot::pathsFor()['evolution']);
        file_put_contents($ledgerPath, "{}\n".'{"schema_version":2}'."\n", FILE_APPEND);

        // Identical snapshot deduplicates cleanly.
        $ledger->record($this->workspace->root, '.symple', str_repeat('2', 32), $sha1, $graph1, $eco1, $anomalies1);
        self::assertSame(1, $this->driver->run('intel', ['action' => 'evolution'])['data']['total_snapshots']);

        $graph2 = $graph1;
        $graph2['nodes']['route:order_submit']['access_control_roles'] = ['ROLE_USER'];
        $graph2['nodes']['route:order_receipt'] = ['id' => 'route:order_receipt', 'kind' => 'route', 'name' => 'order_receipt', 'path' => '/order/receipt', 'methods' => ['GET']];
        $this->writeInstalledPackages(workerMode: true);
        $eco2 = $intel->detectEcosystem($this->workspace->root);
        $anomalies2 = $intel->detectAnomalies($this->workspace->root, '.symple', $graph2, $eco2);
        $ledger->record($this->workspace->root, '.symple', str_repeat('3', 32), hash('sha256', PreparationSnapshot::json($graph2)), $graph2, $eco2, $anomalies2);

        $hist2 = $this->driver->run('intel', ['action' => 'evolution'])['data'];
        self::assertSame(2, $hist2['total_snapshots']);
        self::assertContains('route:order_receipt', $hist2['latest_delta']['added_nodes']);
        self::assertContains('unprotected_mutating_route:high:route:order_submit', $hist2['latest_delta']['resolved_anomalies']);
        self::assertContains('runtime/frankenphp-symfony', array_column($hist2['latest_delta']['ecosystem_changes'], 'package'));
        self::assertNotNull($hist2['trajectory']);
    }

    public function testInvariantsGateAndCliMateParity(): void
    {
        $this->prepareRichApplication();

        $res = $this->driver->assertCliMateParity(
            'intel',
            ['action' => 'invariants', '--check' => true],
            'intel',
            ['action' => 'invariants', 'check' => true],
            expectedExitCode: 2,
        )['cli'];
        self::assertSame('incomplete', $res['status']);
        self::assertFalse($res['data']['complete']);
        self::assertNotEmpty($res['data']['violations']);

        $this->workspace->writeJson('.symple/mago/invariants.json', [
            'domain_boundaries' => [],
            'forbid_anomalies' => [],
            'forbid_severities' => [],
        ]);
        [$passCode, $passPayload] = $this->driver->cli('intel', ['action' => 'invariants', '--check' => true]);
        self::assertSame(0, $passCode);
        self::assertTrue($passPayload['data']['complete']);
        self::assertSame(0, $passPayload['data']['violations_count']);
    }

    /** @return array<string, mixed> */
    private function prepareRichApplication(bool $workerMode = false): array
    {
        $fixture = (new PreparedWorkspaceFixture($this->workspace->root))
            ->writeBaseSkeleton('acme/shop', composerOverrides: [
                'autoload-dev' => ['psr-4' => ['App\\Tests\\' => 'tests/']],
            ])
            ->writeFiles([
                '.env' => "APP_ENV=dev\nSTRIPE_KEY=pk_test_placeholder\n",
                '.env.local' => "STRIPE_KEY=SUPER_SECRET_DO_NOT_LEAK\nMISSING_WEBHOOK_SECRET=SUPER_SECRET_DO_NOT_LEAK\n",
                'config/packages/security.yaml' => "security:\n  firewalls:\n    main:\n      pattern: ^/\n      stateless: false\n  access_control:\n    - { path: ^/admin, roles: ROLE_ADMIN }\n",
                'config/packages/workflow.yaml' => "framework:\n  workflows:\n    order_lifecycle:\n      type: state_machine\n      supports: [App\\Order\\Entity\\Order]\n      places: [draft, submitted, paid]\n",
                'config/services.yaml' => "parameters:\n  app.order_limit: 25\nservices:\n  App\\Order\\OrderService:\n    arguments:\n      \$limit: '%app.order_limit%'\n",
                'translations/messages.en.yaml' => "checkout:\n  submit: Place order\n",
                'assets/controllers/checkout_controller.ts' => "import { TypedController } from '@ux-synapse/core';\nexport default class extends TypedController {}\n",
                'assets/controllers/unused_widget_controller.js' => "import { Controller } from '@hotwired/stimulus';\nexport default class extends Controller {}\n",
                'templates/base.html.twig' => "<!doctype html><html><body>{% block body %}{% endblock %}</body></html>\n",
                'templates/order/checkout.html.twig' => "{% extends 'base.html.twig' %}\n{% block body %}<div {{ stimulus_controller('checkout') }} style=\"color: red;\">{{ 'checkout.submit'|trans }} {{ 'checkout.missing_key'|trans }} <a href=\"{{ path('route_does_not_exist') }}\">Broken</a></div>{% endblock %}\n",
                'templates/orphan_banner.html.twig' => "<div>Nobody renders me</div>\n",
                'templates/broken_syntax.html.twig' => "{% unknown_custom_tag foo %}\n",
                'README.md' => "# Acme Shop\n\n## Checkout Flow\n\nSee `route:order_submit`, `symbol:App\\Order\\OrderService`, and stale `route:deleted_legacy_route`.\nBroken link: [Missing Guide](docs/MISSING.md).\n",
                'src/Order/Entity/Order.php' => "<?php\nnamespace App\\Order\\Entity;\nuse Doctrine\\ORM\\Mapping as ORM;\n#[ORM\\Entity]\nclass Order { #[ORM\\Id] public int \$id = 1; }\n",
                'src/Order/Form/OrderType.php' => "<?php\nnamespace App\\Order\\Form;\nuse Symfony\\Component\\Form\\AbstractType;\nclass OrderType extends AbstractType {}\n",
                'src/Order/Component/OrderSummary.php' => "<?php\nnamespace App\\Order\\Component;\nuse Symfony\\UX\\TwigComponent\\Attribute\\AsTwigComponent;\n#[AsTwigComponent('OrderSummary')]\nfinal class OrderSummary {}\n",
                'src/Order/Message/SendInvoice.php' => "<?php\nnamespace App\\Order\\Message;\nfinal class SendInvoice {}\n",
                'src/Order/Message/UnhandledJob.php' => "<?php\nnamespace App\\Order\\Message;\nfinal class UnhandledJob {}\n",
                'src/Order/Handler/SendInvoiceHandler.php' => "<?php\nnamespace App\\Order\\Handler;\nuse App\\Order\\Message\\SendInvoice;\nuse Symfony\\Component\\Messenger\\Attribute\\AsMessageHandler;\n#[AsMessageHandler]\nfinal class SendInvoiceHandler { public function __invoke(SendInvoice \$m): void {} }\n",
                'src/Order/Event/OrderCancelledEvent.php' => "<?php\nnamespace App\\Order\\Event;\nfinal class OrderCancelledEvent {}\n",
                'src/Order/Command/ReconcileCommand.php' => "<?php\nnamespace App\\Order\\Command;\nuse Symfony\\Component\\Console\\Attribute\\AsCommand;\nuse Symfony\\Component\\Console\\Command\\Command;\n#[AsCommand('app:reconcile')]\nfinal class ReconcileCommand extends Command {}\n",
                'src/Billing/BillingLedger.php' => "<?php\nnamespace App\\Billing;\nuse App\\Order\\CyclePartner;\nfinal class BillingLedger { public function __construct(private readonly CyclePartner \$p) {} }\n",
                'src/Order/CyclePartner.php' => "<?php\nnamespace App\\Order;\nuse App\\Billing\\BillingLedger;\nfinal class CyclePartner { public function __construct(private readonly BillingLedger \$l) {} }\n",
                'src/Order/GodCoordinator.php' => "<?php\nnamespace App\\Order;\nfinal class GodCoordinator {}\n",
                'src/Order/OrderService.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Order;
use App\Billing\BillingLedger;
use App\Order\Entity\Order;
use App\Order\Event\OrderCancelledEvent;
use App\Order\Message\SendInvoice;
use App\Order\Message\UnhandledJob;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
class OrderService
{
    private ?int $lastOrderId = null;

    public function __construct(
        private readonly BillingLedger $billing,
        private readonly MessageBusInterface $bus,
        private readonly EventDispatcherInterface $dispatcher,
        #[Autowire(env: 'STRIPE_KEY')]
        private readonly string $stripeKey,
        #[Autowire(env: 'MISSING_WEBHOOK_SECRET')]
        private readonly string $webhookSecret,
    ) {}

    public function place(Order $order): void
    {
        $this->lastOrderId = $order->id;
        $this->bus->dispatch(new SendInvoice());
        $this->bus->dispatch(new UnhandledJob());
        $this->dispatcher->dispatch(new OrderCancelledEvent());
    }
}
PHP,
                'src/Order/OrderController.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Order;
use App\Order\Form\OrderType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
final class OrderController extends AbstractController
{
    public function __construct(private readonly OrderService $orders) {}

    #[Route('/order/submit', name: 'order_submit', methods: ['POST'])]
    public function submit(): Response
    {
        $this->createForm(OrderType::class);
        return $this->render('order/checkout.html.twig');
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/admin', name: 'admin_dashboard', methods: ['POST'])]
    public function admin(): Response
    {
        return new Response('ok');
    }
}
PHP,
                'tests/OrderCheckoutTest.php' => "<?php\nnamespace App\\Tests;\nuse App\\Order\\OrderController;\nuse PHPUnit\\Framework\\TestCase;\nfinal class OrderCheckoutTest extends TestCase { public function testCheckout(): void { self::assertTrue(class_exists(OrderController::class)); } }\n",
                PreparationSnapshot::pathsFor()['invariants'] => json_encode([
                    'domain_boundaries' => ['Order' => ['forbid' => ['Billing']]],
                    'forbid_anomalies' => ['unprotected_mutating_route'],
                    'forbid_severities' => [],
                ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n",
            ]);

        $this->writeInstalledPackages($workerMode);

        $container = [
            'definitions' => [
                'App\\Order\\OrderController' => ['class' => 'App\\Order\\OrderController', 'arguments' => ['App\\Order\\OrderService'], 'tags' => []],
                'App\\Order\\OrderService' => ['class' => 'App\\Order\\OrderService', 'arguments' => ['App\\Billing\\BillingLedger'], 'tags' => []],
                'App\\Billing\\BillingLedger' => ['class' => 'App\\Billing\\BillingLedger', 'arguments' => ['App\\Order\\CyclePartner'], 'tags' => []],
                'App\\Order\\CyclePartner' => ['class' => 'App\\Order\\CyclePartner', 'arguments' => ['App\\Billing\\BillingLedger'], 'tags' => []],
                'App\\Order\\GodCoordinator' => [
                    'class' => 'App\\Order\\GodCoordinator',
                    'arguments' => ['dep.1', 'dep.2', 'dep.3', 'dep.4', 'dep.5', 'dep.6', 'dep.7', 'dep.8'],
                    'tags' => [],
                ],
                'App\\Order\\Command\\ReconcileCommand' => ['class' => 'App\\Order\\Command\\ReconcileCommand', 'arguments' => [], 'tags' => ['console.command' => [['command' => 'app:reconcile']]]],
            ],
            'aliases' => [],
        ];
        $routes = [
            'order_submit' => ['path' => '/order/submit', 'method' => 'POST', 'defaults' => ['_controller' => 'App\\Order\\OrderController::submit']],
            'admin_dashboard' => ['path' => '/admin', 'method' => 'POST', 'defaults' => ['_controller' => 'App\\Order\\OrderController::admin']],
        ];
        $messenger = [
            'messenger.bus.default' => ['messages' => ['App\\Order\\Message\\SendInvoice' => ['App\\Order\\Handler\\SendInvoiceHandler']]],
        ];

        return $fixture->publishPrepared(
            container: $container,
            routes: $routes,
            events: [],
            messenger: $messenger,
            twigDebug: [],
            preparationId: str_repeat('e', 32),
        );
    }

    private function writeInstalledPackages(bool $workerMode): void
    {
        $extra = [
            ['name' => 'symfony/framework-bundle', 'version' => '8.3.x-dev'],
            ['name' => 'symfony/security-bundle', 'version' => '8.3.x-dev'],
            ['name' => 'symfony/twig-bundle', 'version' => '8.3.x-dev'],
            ['name' => 'symfony/ai-mate-composer-plugin', 'version' => '1.0.0-BETA1'],
            ['name' => 'doctrine/orm', 'version' => '3.3.0'],
        ];
        if ($workerMode) {
            $extra[] = ['name' => 'runtime/frankenphp-symfony', 'version' => '0.2.0'];
        }
        (new PreparedWorkspaceFixture($this->workspace->root))->writeInstalledPackages($extra);
    }
}
