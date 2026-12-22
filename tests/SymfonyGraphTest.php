<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\Console\Application;
use Minspec\Symple\Mate\Capabilities;
use Minspec\Symple\Operations;
use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\SymfonyGraphBuilder;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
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
            $this->sampleTwigDebug(),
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

        // Broken custom Twig tag is explicitly recorded as incomplete (never silently dropped).
        self::assertFalse($graph['graph_complete']);
        self::assertTrue($graph['nodes']['template:custom_tag.html.twig']['parse_incomplete']);
        self::assertContains('templates/custom_tag.html.twig', array_column($graph['incomplete_files'], 'file'));

        // Anonymous class inside a method must NOT clobber subsequent methods in the outer class.
        self::assertArrayHasKey('symbol:App\\Controller\\HomeController::afterAnonymous', $graph['nodes']);

        // Invokable controller bridges route -> class --invokes--> __invoke -> renders -> template.
        self::assertContains(['route:app_invokable', 'handled_by', 'symbol:App\\Controller\\InvokableController'], $edges);
        self::assertContains(['symbol:App\\Controller\\InvokableController', 'invokes', 'symbol:App\\Controller\\InvokableController::__invoke'], $edges);
        self::assertContains(['symbol:App\\Controller\\InvokableController::__invoke', 'declares_route', 'route:app_invokable'], $edges);
        self::assertContains(['symbol:App\\Controller\\InvokableController::__invoke', 'renders', 'template:invokable.html.twig'], $edges);

        // Class-level #[Route(name: 'admin_')] concatenates with method-level #[Route(name: 'users')] -> admin_users.
        self::assertContains(['symbol:App\\Controller\\AdminController::users', 'declares_route', 'route:admin_users'], $edges);
        self::assertArrayNotHasKey('route:admin_', $graph['nodes']);
        self::assertArrayNotHasKey('route:users', $graph['nodes']);

        // PHP attribute nodes + uses_trait + typed DI calls + variable-held event dispatch.
        self::assertContains(['symbol:App\\Controller\\AdminController::users', 'has_attribute', 'attribute:Symfony\\Component\\Security\\Http\\Attribute\\IsGranted'], $edges);
        self::assertContains(['symbol:App\\Controller\\HomeController', 'uses_trait', 'symbol:App\\Controller\\AuditTrait'], $edges);
        self::assertContains(['symbol:App\\Controller\\HomeController::index', 'calls', 'symbol:App\\Contract::fee'], $edges);
        self::assertContains(['symbol:App\\Contract::fee', 'implemented_by', 'symbol:App\\LocalGateway::fee'], $edges);
        self::assertContains(['symbol:App\\Controller\\HomeController::afterAnonymous', 'dispatches_event', 'event:App\\Event\\OrderPlaced'], $edges);

        // Untyped/non-Symfony generate() and render() calls MUST NOT create phantom route or template nodes!
        self::assertArrayNotHasKey('route:phantom_token', $graph['nodes']);
        self::assertArrayNotHasKey('template:phantom_markdown', $graph['nodes']);

        // Real Symfony Twig tags ({% trans %}, {% form_theme %}, {% use %}, ternary extends, array include, @Admin namespace).
        self::assertContains(['template:home.html.twig', 'extends', 'template:ajax.html.twig'], $edges);
        self::assertContains(['template:home.html.twig', 'uses_template', 'template:blocks.html.twig'], $edges);
        self::assertContains(['template:home.html.twig', 'uses_form_theme', 'template:bootstrap_5_layout.html.twig'], $edges);
        self::assertContains(['template:home.html.twig', 'references_route', 'route:app_inside_trans'], $edges);
        self::assertContains(['template:home.html.twig', 'includes', 'template:partials/fallback_nav.html.twig'], $edges);
        self::assertArrayHasKey('template:@Admin/dashboard.html.twig', $graph['nodes']);
        self::assertContains(['template:@Admin/dashboard.html.twig', 'extends', 'template:base.html.twig'], $edges);

        // Dynamic render/include expressions are surfaced explicitly instead of silently dropped.
        $dynamicKinds = array_map(static fn (array $d): array => [$d['from'], $d['kind']], $graph['dynamic_edges']);
        self::assertContains(['symbol:App\\Controller\\HomeController::afterAnonymous', 'renders'], $dynamicKinds);
        self::assertContains(['template:home.html.twig', 'includes'], $dynamicKinds);

        // YAML config provenance attached to routes and services (zero regex).
        self::assertSame('config/routes.yaml', $graph['nodes']['route:app_checkout']['config_file']);
        self::assertSame('config/services.yaml', $graph['nodes']['service:App\\Contract']['config_file']);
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

        // 6. Attribute impact lookup finds secured controller method.
        $attrImpact = $this->operations->run('graph', [
            'project_root' => $this->root,
            'action' => 'impact',
            'query' => 'attribute:Symfony\\Component\\Security\\Http\\Attribute\\IsGranted',
            'depth' => 1,
        ]);
        self::assertSame('completed', $attrImpact['status']);
        self::assertContains('symbol:App\\Controller\\AdminController::users', array_column($attrImpact['data']['nodes'], 'id'));
        self::assertFalse($attrImpact['data']['graph_complete']);
        self::assertGreaterThan(0, $attrImpact['data']['incomplete_files_count']);

        // 7. Invokable controller multi-hop traversal reaches rendered template.
        $invokableOut = $this->operations->run('graph', [
            'project_root' => $this->root,
            'action' => 'neighbors',
            'query' => 'route:app_invokable',
            'direction' => 'out',
            'depth' => 3,
        ]);
        $invIds = array_column($invokableOut['data']['nodes'], 'id');
        self::assertContains('symbol:App\\Controller\\InvokableController::__invoke', $invIds);
        self::assertContains('template:invokable.html.twig', $invIds);

        // 8. Node lookup parity between CLI and Mate.
        self::assertSame(0, $tester->execute([
            'action' => 'node',
            'query' => 'route:app_home',
            '--project-root' => $this->root,
            '--format' => 'json',
        ]));
        $nodeCli = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($nodeCli, ResponseEncoder::decode($mate->graph('node', 'route:app_home'))['untrusted_data']);
    }

    public function testPreparedTwigComponentsConnectCustomerEditToModalAndBack(): void
    {
        $controller = 'App\\Controller\\CustomerController::edit';
        $graph = (new PreparedWorkspaceFixture($this->root))->writeBaseSkeleton()->writeFiles([
            'src/Controller/CustomerController.php' => <<<'PHP'
<?php
namespace App\Controller;
use App\Form\CustomerType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;

final class CustomerController extends AbstractController
{
    public function edit()
    {
        $form = $this->createForm(CustomerType::class);
        return $this->render('customer/edit.html.twig', ['form' => $form]);
    }
}
PHP,
            'src/Form/CustomerType.php' => '<?php namespace App\Form; final class CustomerType extends \Symfony\Component\Form\AbstractType {}',
            'templates/customer/edit.html.twig' => <<<'TWIG'
{% form_theme form 'bootstrap_5_layout.html.twig' %}
<twig:Modal title="Edit">
    <twig:Modal:Trigger><twig:Button {{ ...attrs }} /></twig:Modal:Trigger>
    {% include 'customer/_form.html.twig' %}
</twig:Modal>
TWIG,
            'templates/customer/_form.html.twig' => '{{ form(form) }}',
            'templates/components/Modal.html.twig' => '{% props title %}<dialog>{{ title }}{{ block("content") }}</dialog>',
            'templates/components/Modal/Trigger.html.twig' => '<span>{{ block("content") }}</span>',
        ])->publishPrepared(routes: [
            'customer_edit' => ['path' => '/customers/{id}/edit', 'defaults' => ['_controller' => $controller]],
        ]);

        self::assertSame([], $graph['incomplete_files']);
        $project = ['project_root' => $this->root];
        $neighbors = $this->operations->run('graph', $project + [
            'action' => 'neighbors', 'query' => 'route:customer_edit', 'direction' => 'out', 'depth' => 4,
        ]);
        self::assertTrue($neighbors['data']['graph_complete']);
        $edges = array_map(static fn (array $e): array => [$e['from'], $e['kind'], $e['to']], $neighbors['data']['edges']);
        $edit = 'template:customer/edit.html.twig';
        self::assertContains(['symbol:'.$controller, 'uses_form', 'form:App\\Form\\CustomerType'], $edges);
        self::assertContains([$edit, 'uses_form_theme', 'template:bootstrap_5_layout.html.twig'], $edges);
        self::assertContains([$edit, 'includes', 'template:customer/_form.html.twig'], $edges);
        foreach (['Modal', 'Modal:Trigger', 'Button'] as $name) {
            self::assertContains([$edit, 'uses_component', 'component:'.$name], $edges);
        }
        self::assertContains(['component:Modal', 'renders', 'template:components/Modal.html.twig'], $edges);
        self::assertContains(['component:Modal:Trigger', 'renders', 'template:components/Modal/Trigger.html.twig'], $edges);

        $sim = $this->operations->run('intel', $project + ['action' => 'simulate', 'targets' => 'component:Modal']);
        self::assertSame('completed', $sim['status']);
        self::assertSame(['component:Modal'], $sim['data']['seed_nodes']);
        self::assertContains('route:customer_edit', $sim['data']['impacted_by_layer']['route']);

        $broken = $this->operations->run('intel', $project + ['action' => 'anomalies', 'category' => 'broken_reference']);
        self::assertSame(['component:Button'], array_column($broken['data']['anomalies'], 'target'));
    }

    public function testComponentEvidencePreservesNestedSlotsAndExpressionReferences(): void
    {
        (new PreparedWorkspaceFixture($this->root))->writeFiles([
            'templates/compose.html.twig' => <<<'TWIG'
{# <twig:Comment /> #}{{ '<twig:String />' }}
{% verbatim %}<twig:Example>{% endverbatim %}
<twig:Dialog
    title="{{ 2 > 1 ? '>' : 'a' }}" {{ ...(open ? {url: path('show')} : {}) }}>
    <twig:block name="title">Title</twig:block>
    <twig:Dialog:Panel><twig:block name="icon"><twig:ux:icon /></twig:block></twig:Dialog:Panel>
    <twig:block name='footer'>Close</twig:block>
</twig:Dialog>
{% component 'Card' with {label: 'Caption'} %}{% block title %}{{ path('edit') }}{% endblock %}{% endcomponent %}
{% component (kind) with {label: 'Dynamic'} %}{% block title %}Title{% endblock %}{% endcomponent %}
<twig:component is="Button" />
<twig:component :is="widget" />
TWIG,
            'templates/components/Dialog.html.twig' => <<<'TWIG'
{%- props
    ## Default link
    link = path('help'), title
-%}
{% block content %}{% endblock %}
TWIG,
        ]);

        $graph = (new SymfonyGraphBuilder())->build($this->root, []);
        self::assertSame([], $graph['incomplete_files']);
        self::assertSame(['link', 'title'], $graph['nodes']['component:Dialog']['props']);
        self::assertSame(['link', 'title'], $graph['nodes']['template:components/Dialog.html.twig']['props']);
        $uses = array_filter($graph['edges'], static fn (array $edge): bool => 'uses_component' === $edge['kind']);
        $evidence = array_column($uses, 'meta', 'to');
        self::assertSame(['component:Button', 'component:Card', 'component:Dialog', 'component:Dialog:Panel', 'component:ux:icon'], array_keys($evidence));
        self::assertSame([
            'file' => 'templates/compose.html.twig',
            'has_children' => true,
            'line' => 3,
            'position' => 0,
            'self_closing' => false,
            'slots' => ['footer', 'title'],
        ], $evidence['component:Dialog']);
        self::assertSame(['icon'], $evidence['component:Dialog:Panel']['slots']);
        self::assertTrue($evidence['component:ux:icon']['self_closing']);
        self::assertFalse($evidence['component:ux:icon']['has_children']);
        self::assertSame(['title'], $evidence['component:Card']['slots']);
        self::assertSame([], $graph['nodes']['template:compose.html.twig']['blocks']);
        self::assertSame(['uses_component', 'uses_component'], array_column($graph['dynamic_edges'], 'kind'));
        self::assertSame([10, 12], array_column($graph['dynamic_edges'], 'line'));
        foreach (['show', 'edit', 'help'] as $route) {
            self::assertArrayHasKey('route:'.$route, $graph['nodes']);
        }
    }

    public function testComponentTemplateChangesReachEachUsageAndItsParentTemplate(): void
    {
        $graph = (new PreparedWorkspaceFixture($this->root))->writeBaseSkeleton()->writeFiles([
            'templates/customer/index.html.twig' => "{% include 'customer/_table.html.twig' %}",
            'templates/customer/_table.html.twig' => '<twig:DataTable /><twig:DataTable />',
            'templates/components/DataTable.html.twig' => '{% props rows = [] %}{% if rows is readable_by_user %}Rows{% endif %}',
        ])->publishPrepared();
        self::assertSame([], $graph['incomplete_files']);
        $uses = array_filter($graph['edges'], static fn (array $e): bool => 'uses_component' === $e['kind']);
        self::assertSame([0, 1], array_column(array_column($uses, 'meta'), 'position'));

        $result = $this->operations->run('intel', [
            'project_root' => $this->root,
            'action' => 'simulate',
            'query' => 'templates/components/DataTable.html.twig',
        ]);
        self::assertTrue($result['data']['complete']);
        self::assertContains('component:DataTable', $result['data']['seed_nodes']);
        self::assertContains('template:customer/_table.html.twig', $result['data']['impacted_by_layer']['template']);
        self::assertContains('template:customer/index.html.twig', $result['data']['impacted_by_layer']['template']);
    }

    public function testNativeBlockNamesCanBeReusedAcrossMarkupComponents(): void
    {
        (new PreparedWorkspaceFixture($this->root))->writeFiles([
            'templates/blocks.html.twig' => <<<'TWIG'
{% block page %}
    <twig:Card>{% block footer %}{{ path('show') }}{% endblock footer %}</twig:Card>
    <twig:Modal>{% block footer %}{% component Button %}{% block label %}Save{% endblock %}{% endcomponent %}{% endblock %}</twig:Modal>
{% endblock %}
TWIG,
        ]);
        $graph = (new SymfonyGraphBuilder())->build($this->root, []);
        self::assertSame([], $graph['incomplete_files']);
        self::assertSame(['page'], $graph['nodes']['template:blocks.html.twig']['blocks']);
        self::assertArrayHasKey('route:show', $graph['nodes']);
        $evidence = array_column($graph['edges'], 'meta', 'to');
        self::assertSame(['footer'], $evidence['component:Card']['slots']);
        self::assertSame(['footer'], $evidence['component:Modal']['slots']);
        self::assertSame(['label'], $evidence['component:Button']['slots']);
    }

    public function testComponentParsingKeepsRealFailuresAndClassMappings(): void
    {
        (new PreparedWorkspaceFixture($this->root))->writeFiles([
            'src/Twig/Components/Widget.php' => <<<'PHP'
<?php
namespace App\Twig\Components;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
#[AsLiveComponent(name: 'Widget', template: 'components/custom.html.twig')]
final class Widget {}
PHP,
            'templates/components/Widget.html.twig' => 'Different layout',
            'templates/components/custom.html.twig' => '{% props label %}{{ label }}',
            'templates/broken.html.twig' => '{% props foo = %}',
            'templates/malformed.html.twig' => '<twig:Widget></twig:Other>',
            'templates/missing-name.html.twig' => '<twig:Widget><twig:block>Hi</twig:block></twig:Widget>',
            'templates/missing-slot-end.html.twig' => '<twig:Widget><twig:block name="footer">Hi</twig:Widget>',
            'templates/spread.html.twig' => '<twig:Widget />{{ ...attrs }}',
            'templates/valid.html.twig' => '<twig:Widget />',
        ]);

        $graph = (new SymfonyGraphBuilder())->build($this->root, []);
        self::assertFalse($graph['graph_complete']);
        self::assertSame([
            'templates/broken.html.twig',
            'templates/malformed.html.twig',
            'templates/missing-name.html.twig',
            'templates/missing-slot-end.html.twig',
            'templates/spread.html.twig',
        ], array_column($graph['incomplete_files'], 'file'));
        self::assertTrue($graph['nodes']['template:broken.html.twig']['parse_incomplete']);
        self::assertTrue($graph['nodes']['component:Widget']['live']);
        self::assertSame(['label'], $graph['nodes']['component:Widget']['props']);
        self::assertSame('src/Twig/Components/Widget.php', $graph['nodes']['component:Widget']['file']);
        self::assertArrayNotHasKey('component:custom', $graph['nodes']);
        $renders = array_filter($graph['edges'], static fn (array $edge): bool => 'component:Widget' === $edge['from'] && 'renders' === $edge['kind']);
        self::assertSame(['template:components/custom.html.twig'], array_column($renders, 'to'));
    }

    public function testGraphExtractsFullSymfonyDomainLayersCrossLayerDocsAndBrowserCorrelation(): void
    {
        $this->writePreparedGraphProject();

        // Add Doctrine Entity + Relation, Security IsGranted, FormType, Twig Component, YAML parameters/messenger, and Markdown doc.
        mkdir($this->root.'/src/Entity', 0777, true);
        mkdir($this->root.'/src/Form', 0777, true);
        mkdir($this->root.'/src/Twig/Components', 0777, true);
        mkdir($this->root.'/docs', 0777, true);
        mkdir($this->root.'/config/packages', 0777, true);

        file_put_contents($this->root.'/src/Entity/Customer.php', <<<'PHP'
<?php
namespace App\Entity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'customers')]
final class Customer {}
PHP);
        file_put_contents($this->root.'/src/Entity/Order.php', <<<'PHP'
<?php
namespace App\Entity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: \App\Repository\OrderRepository::class)]
#[ORM\Table(name: 'orders')]
final class Order
{
    #[ORM\ManyToOne(targetEntity: Customer::class, inversedBy: 'orders')]
    private ?Customer $customer = null;
}
PHP);
        file_put_contents($this->root.'/src/Form/OrderType.php', <<<'PHP'
<?php
namespace App\Form;
use App\Entity\Order;
use Symfony\Component\Form\AbstractType;

final class OrderType extends AbstractType
{
    public function configureOptions(object $resolver): void
    {
        $resolver->setDefaults(['data_class' => Order::class]);
    }
}
PHP);
        file_put_contents($this->root.'/src/Twig/Components/OrderBadge.php', <<<'PHP'
<?php
namespace App\Twig\Components;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

#[AsTwigComponent(name: 'OrderBadge', template: 'components/order_badge.html.twig')]
final class OrderBadge
{
    public function __construct(#[Autowire(param: 'app.currency')] private string $currency) {}
}
PHP);
        mkdir($this->root.'/templates/components', 0777, true);
        file_put_contents($this->root.'/templates/components/order_badge.html.twig', '<span>{{ currency }}</span>');
        file_put_contents(
            $this->root.'/templates/home.html.twig',
            str_replace('{% endblock %}', "    {{ component('OrderBadge') }}\n{% endblock %}", (string) file_get_contents($this->root.'/templates/home.html.twig')),
        );
        file_put_contents($this->root.'/config/packages/messenger.yaml', <<<'YAML'
parameters:
    app.currency: USD
framework:
    messenger:
        routing:
            App\Message\OrderPlaced: async
YAML);
        file_put_contents($this->root.'/docs/CHECKOUT.md', <<<'MD'
# Checkout Guide

## Order Lifecycle

Route `route:app_home` renders `template:home.html.twig` and persists `entity:App\Entity\Order`.
MD);

        // Rebuild prepared graph + manifest with the new domain files.
        $paths = PreparationSnapshot::pathsFor();
        $container = $this->sampleContainerReference();
        $referenceBytes = json_encode($container, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $graphBytes = PreparationSnapshot::json((new SymfonyGraphBuilder())->build(
            $this->root,
            $container,
            $this->sampleRoutes(),
            $this->sampleEvents(),
            $this->sampleMessenger(),
            $this->sampleTwigDebug(),
        ));
        file_put_contents($this->root.'/'.$paths['graph'], $graphBytes);
        $snapshot = (new PreparationSnapshot())->snapshot($this->root, 'vendor');
        $manifest = json_decode((string) file_get_contents($this->root.'/'.$paths['manifest']), true, 64, JSON_THROW_ON_ERROR);
        $manifest['graph_sha256'] = hash('sha256', $graphBytes);
        $manifest['inputs_sha256'] = $snapshot['sha256'];
        $manifest['input_files'] = $snapshot['files'];
        file_put_contents($this->root.'/'.$paths['manifest'], PreparationSnapshot::json($manifest));

        $orderNode = $this->operations->run('graph', [
            'project_root' => $this->root,
            'action' => 'node',
            'query' => 'entity:App\\Entity\\Order',
        ]);
        self::assertSame('completed', $orderNode['status']);
        self::assertTrue($orderNode['data']['found']);
        self::assertSame('orders', $orderNode['data']['node']['table']);
        self::assertSame('App\\Repository\\OrderRepository', $orderNode['data']['node']['repository']);
        self::assertContains('relates_to', array_column($orderNode['data']['outgoing'], 'kind'));
        self::assertContains('managed_by', array_column($orderNode['data']['outgoing'], 'kind'));
        self::assertSame('docs/CHECKOUT.md', $orderNode['data']['doc_references'][0]['file']);

        $permNode = $this->operations->run('graph', [
            'project_root' => $this->root,
            'action' => 'node',
            'query' => 'permission:ROLE_ADMIN',
        ]);
        self::assertTrue($permNode['data']['found']);
        self::assertContains('symbol:App\\Controller\\AdminController::users', array_column($permNode['data']['incoming'], 'from'));

        $formNode = $this->operations->run('graph', [
            'project_root' => $this->root,
            'action' => 'node',
            'query' => 'form:App\\Form\\OrderType',
        ]);
        self::assertTrue($formNode['data']['found']);
        self::assertContains('binds_entity', array_column($formNode['data']['outgoing'], 'kind'));

        $compImpact = $this->operations->run('graph', [
            'project_root' => $this->root,
            'action' => 'impact',
            'query' => 'component:OrderBadge',
            'depth' => 3,
        ]);
        self::assertContains('template:home.html.twig', array_column($compImpact['data']['nodes'], 'id'));
        self::assertSame('docs/CHECKOUT.md', $compImpact['data']['doc_references'][0]['file']);

        $paramNode = $this->operations->run('graph', [
            'project_root' => $this->root,
            'action' => 'node',
            'query' => 'parameter:app.currency',
        ]);
        self::assertTrue($paramNode['data']['found']);
        self::assertContains('uses_parameter', array_column($paramNode['data']['incoming'], 'kind'));
        self::assertContains('defines_parameter', array_column($paramNode['data']['incoming'], 'kind'));

        // Editing a Markdown doc updates live doc_references WITHOUT invalidating compiled PHP preparation!
        file_put_contents($this->root.'/docs/CHECKOUT.md', "# Checkout\n\n## Updated Section\n\nStill uses `route:app_home`.\n");
        $stillFresh = $this->operations->run('graph', [
            'project_root' => $this->root,
            'action' => 'node',
            'query' => 'route:app_home',
        ]);
        self::assertSame('completed', $stillFresh['status']);
        self::assertSame('updated-section', $stillFresh['data']['doc_references'][0]['slug']);

        // Browser diagnostics correlates captured HTTP responses with compiled semantic route/handler nodes.
        mkdir($this->root.'/var/symple', 0777, true);
        file_put_contents($this->root.'/var/symple/browser-diagnostics.json', json_encode([
            'version' => 1,
            'responses' => [[
                'requestId' => 1,
                'method' => 'GET',
                'url' => 'http://127.0.0.1:8000/',
                'turboFrame' => null,
                'token' => 'abc123',
                'status' => 200,
            ]],
            'requestFailures' => [],
            'pageErrors' => [],
        ], JSON_THROW_ON_ERROR));
        $browser = $this->operations->run('browser-diagnostics', ['project_root' => $this->root]);
        self::assertSame('completed', $browser['status']);
        self::assertSame('route:app_home', $browser['data']['responses'][0]['semanticNode']);
        self::assertSame('symbol:App\\Controller\\HomeController::index', $browser['data']['responses'][0]['handlerSymbol']);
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

    public function testGraphRejectsNegativeDepthAndInvalidLimitAcrossAllConsumersAndTruncatesCleanly(): void
    {
        $this->writePreparedGraphProject();
        $tester = new CommandTester((new Application($this->operations))->find('graph'));
        $mate = new Capabilities($this->operations, $this->root);

        // 1. Negative depth MUST fail with invalid_input across Operations, CLI, and Mate.
        $opNegDepth = $this->operations->run('graph', [
            'project_root' => $this->root,
            'action' => 'neighbors',
            'query' => 'route:app_home',
            'depth' => -1,
        ]);
        self::assertSame('failed', $opNegDepth['status']);
        self::assertSame('invalid_input', $opNegDepth['error']['type']);

        self::assertSame(1, $tester->execute([
            'action' => 'neighbors',
            'query' => 'route:app_home',
            '--depth' => '-1',
            '--project-root' => $this->root,
            '--format' => 'json',
        ]));
        $cliNegDepth = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('failed', $cliNegDepth['status']);
        self::assertSame('invalid_input', $cliNegDepth['error']['type']);

        $mateNegDepth = ResponseEncoder::decode($mate->graph('neighbors', 'route:app_home', depth: -1))['untrusted_data'];
        self::assertSame('failed', $mateNegDepth['status'], 'Mate symple_graph must reject negative depth instead of falling back to default.');
        self::assertSame('invalid_input', $mateNegDepth['error']['type']);

        // 2. Depth=0 in Mate still uses the action default (1 for neighbors, 3 for impact).
        $mateDefaultDepth = ResponseEncoder::decode($mate->graph('impact', 'template:base.html.twig', depth: 0))['untrusted_data'];
        self::assertSame('completed', $mateDefaultDepth['status']);
        self::assertSame(3, $mateDefaultDepth['data']['depth']);

        // 3. Invalid limits (0, -1, 201) fail across CLI and Mate.
        foreach ([0, -1, 201] as $badLimit) {
            $mateBadLimit = ResponseEncoder::decode($mate->graph('neighbors', 'route:app_home', limit: $badLimit))['untrusted_data'];
            self::assertSame('failed', $mateBadLimit['status']);
            self::assertSame('invalid_input', $mateBadLimit['error']['type']);
        }

        // 4. Small traversal limit caps returned nodes and sets truncated=true identically across CLI and Mate.
        self::assertSame(0, $tester->execute([
            'action' => 'neighbors',
            'query' => 'route:app_home',
            '--direction' => 'out',
            '--depth' => '3',
            '--limit' => '2',
            '--project-root' => $this->root,
            '--format' => 'json',
        ]));
        $cliTruncated = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('completed', $cliTruncated['status']);
        self::assertTrue($cliTruncated['data']['truncated']);
        self::assertCount(2, $cliTruncated['data']['nodes']);

        $mateTruncated = ResponseEncoder::decode($mate->graph('neighbors', 'route:app_home', direction: 'out', depth: 3, limit: 2))['untrusted_data'];
        self::assertSame($cliTruncated, $mateTruncated);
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
            'config/services.yaml' => "services:\n    App\\Contract:\n        alias: App\\LocalGateway\n",
            'config/routes.yaml' => "app_checkout:\n    path: /checkout\n    controller: App\\Controller\\CheckoutController::show\n",
            'mago.toml' => "extends = [\".symple/mago/config.toml\"]\n",
            'src/Contract.php' => "<?php\nnamespace App;\ninterface Contract { public function fee(): int; }\n",
            'src/LocalGateway.php' => "<?php\nnamespace App;\nfinal class LocalGateway implements Contract { public function fee(): int { return 3; } }\n",
            'src/Consumer.php' => "<?php\nnamespace App;\nfinal class Consumer { public function __construct(private Contract \$gw) {} }\n",
            'src/Event/OrderPlaced.php' => "<?php\nnamespace App\\Event;\nfinal class OrderPlaced {}\n",
            'src/Message/SendReceipt.php' => "<?php\nnamespace App\\Message;\nfinal class SendReceipt {}\n",
            'src/Command/SyncCommand.php' => "<?php\nnamespace App\\Command;\nuse Symfony\\Component\\Console\\Attribute\\AsCommand;\n#[AsCommand(name: 'app:sync')]\nfinal class SyncCommand {}\n",
            'src/Service/TokenGenerator.php' => "<?php\nnamespace App\\Service;\nfinal class TokenGenerator { public function generate(string \$kind): string { return \$kind; } }\n",
            'src/Service/MarkdownRenderer.php' => "<?php\nnamespace App\\Service;\nfinal class MarkdownRenderer { public function render(string \$md): string { return \$md; } }\n",
            'src/Controller/AuditTrait.php' => "<?php\nnamespace App\\Controller;\ntrait AuditTrait {}\n",
            'src/Controller/InvokableController.php' => <<<'PHP'
<?php
namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/invokable', name: 'app_invokable')]
final class InvokableController extends AbstractController
{
    public function __invoke(): string
    {
        return $this->render('invokable.html.twig');
    }
}
PHP,
            'src/Controller/AdminController.php' => <<<'PHP'
<?php
namespace App\Controller;

use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin', name: 'admin_')]
final class AdminController
{
    #[Route('/users', name: 'users')]
    #[IsGranted('ROLE_ADMIN')]
    public function users(): string
    {
        return 'ok';
    }
}
PHP,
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

    public function __construct(
        private Contract $gateway,
        private TokenGenerator $tokens,
        private MarkdownRenderer $markdown,
    ) {
    }

    #[Route('/', name: 'app_home')]
    public function index(MessageBusInterface $messageBus): string
    {
        $this->gateway->fee();
        $this->tokens->generate('phantom_token');
        $this->markdown->render('phantom_markdown');
        $helper = new class {
            public function noop(): void {}
        };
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
            'vendor/autoload.php' => "<?php // fixture autoload\n",
            'vendor/composer/installed.json' => json_encode(['packages' => array_map(
                static fn (string $name, string $version): array => ['name' => $name, 'version' => $version],
                array_keys(PreparationSnapshot::REQUIREMENTS),
                array_values(PreparationSnapshot::REQUIREMENTS),
            )], JSON_THROW_ON_ERROR),
            'vendor/carthage-software/mago/composer/src/Sdk/Worker.php' => "<?php // sdk\n",
            'vendor/byte-kitsune/mago-symfony-wiring/src/Extension.php' => "<?php // wiring\n",
            'vendor/byte-kitsune/mago-symfony-wiring/bin/create-container-reference.php' => "<?php // exporter\n",
        ];

        if ($withTemplates) {
            $files['templates/base.html.twig'] = "<html>{% block body %}{% endblock %}</html>\n";
            $files['templates/ajax.html.twig'] = "<div>{% block body %}{% endblock %}</div>\n";
            $files['templates/blocks.html.twig'] = "{% block shared %}{% endblock %}\n";
            $files['templates/invokable.html.twig'] = "<p>invokable</p>\n";
            $files['templates/partials/nav.html.twig'] = "<nav>nav</nav>\n";
            $files['templates/partials/fallback_nav.html.twig'] = "<nav>fallback</nav>\n";
            $files['templates/home.html.twig'] = <<<'TWIG'
{% extends is_ajax ? 'ajax.html.twig' : 'base.html.twig' %}
{% use 'blocks.html.twig' %}
{% trans_default_domain 'messages' %}
{% form_theme form 'bootstrap_5_layout.html.twig' %}
{% block body %}
    {% trans %}Hello <a href="{{ path('app_inside_trans') }}">link</a>{% endtrans %}
    {% include ['partials/nav.html.twig', 'partials/fallback_nav.html.twig'] %}
    {% include dynamic_partial %}
    <a href="{{ path('app_checkout') }}">Go</a>
{% endblock %}
TWIG;
            $files['templates/custom_tag.html.twig'] = "{% unknown_custom_tag foo %}\n";
            $files['admin_templates/dashboard.html.twig'] = "{% extends 'base.html.twig' %}\n";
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
        (new PreparedWorkspaceFixture($this->root))->publishPrepared(
            container: $this->sampleContainerReference(),
            publishGraph: true,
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
            'app_invokable' => [
                'path' => '/invokable',
                'method' => 'GET',
                'host' => 'ANY',
                'scheme' => 'ANY',
                'defaults' => ['_controller' => 'App\\Controller\\InvokableController'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function sampleTwigDebug(): array
    {
        return [
            'loader_paths' => [
                '(None)' => ['templates'],
                '@Admin' => ['admin_templates'],
                '@Maker' => ['vendor/symfony/maker-bundle/templates'],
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
