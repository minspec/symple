<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\Adapter\Source\TwigFactSource;
use Minspec\Symple\AstQuery;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Engine\WorkspaceModel;
use Minspec\Symple\SymfonyGraphBuilder;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
use Minspec\Symple\Tests\Support\SurfaceDriver;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;

final class TwigComponentTest extends TestCase
{
    private TempWorkspace $workspace;
    private PreparedWorkspaceFixture $fixture;
    private SurfaceDriver $driver;

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('symple-twig-components');
        $this->fixture = (new PreparedWorkspaceFixture($this->workspace->root))->writeBaseSkeleton();
        $this->driver = new SurfaceDriver($this->workspace->root);
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public function testPreparedTwigComponentsConnectCustomerEditToModalAndBack(): void
    {
        $controller = 'App\\Controller\\CustomerController::edit';
        $graph = $this->fixture->writeFiles([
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
        $neighbors = $this->driver->run('graph', [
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

        $sim = $this->driver->run('intel', ['action' => 'simulate', 'targets' => 'component:Modal']);
        self::assertSame('completed', $sim['status']);
        self::assertSame(['component:Modal'], $sim['data']['seed_nodes']);
        self::assertContains('route:customer_edit', $sim['data']['impacted_by_layer']['route']);

        $broken = $this->driver->run('intel', ['action' => 'anomalies', 'category' => 'broken_reference']);
        self::assertSame(['component:Button'], array_column($broken['data']['anomalies'], 'target'));
    }

    public function testComponentEvidencePreservesNestedSlotsAndExpressionReferences(): void
    {
        $this->fixture->writeFiles([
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

        $graph = (new SymfonyGraphBuilder())->build($this->workspace->root, []);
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
        $graph = $this->fixture->writeFiles([
            'templates/customer/index.html.twig' => "{% include 'customer/_table.html.twig' %}",
            'templates/customer/_table.html.twig' => '<twig:DataTable /><twig:DataTable />',
            'templates/components/DataTable.html.twig' => '{% props rows = [] %}{% if rows is readable_by_user %}Rows{% endif %}',
        ])->publishPrepared();
        self::assertSame([], $graph['incomplete_files']);
        $uses = array_filter($graph['edges'], static fn (array $e): bool => 'uses_component' === $e['kind']);
        self::assertSame([0, 1], array_column(array_column($uses, 'meta'), 'position'));

        $result = $this->driver->run('intel', [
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
        $this->fixture->writeFiles([
            'templates/blocks.html.twig' => <<<'TWIG'
{% block page %}
    <twig:Card>{% block footer %}{{ path('show') }}{% endblock footer %}</twig:Card>
    <twig:Modal>{% block footer %}{% component Button %}{% block label %}Save{% endblock %}{% endcomponent %}{% endblock %}</twig:Modal>
{% endblock %}
TWIG,
        ]);
        $graph = (new SymfonyGraphBuilder())->build($this->workspace->root, []);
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
        $this->fixture->writeFiles([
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

        $graph = (new SymfonyGraphBuilder())->build($this->workspace->root, []);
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

    public function testScopedTwigQueriesFindComponentUsagesAndDeclaredProps(): void
    {
        $ast = new AstQuery();
        $path = 'templates/table.html.twig';
        $this->fixture->writeFiles([
            $path => <<<'TWIG'
{% props rows,
    label = 'default title' %}
{% if rows is readable_by_user %}
    <twig:DataTable {{ ...attrs }}><twig:block name="cell_edit">Edit</twig:block></twig:DataTable>
{% endif %}
{# <twig:Ignored /> #}
{% component 'Item:Badge' %}Example{% endcomponent %}
TWIG,
        ]);

        $components = $ast->query($this->workspace->root, 'twig', ['kind' => 'component', 'path' => $path]);
        self::assertTrue($components['complete']);
        self::assertSame(['DataTable', 'Item:Badge'], array_column($components['matches'], 'name'));
        self::assertSame(4, $components['matches'][0]['line']);
        self::assertSame(['cell_edit'], $components['matches'][0]['slots']);
        $props = $ast->query($this->workspace->root, 'twig', ['kind' => 'prop', 'path' => $path]);
        self::assertTrue($props['complete']);
        self::assertSame([
            ['file' => $path, 'line' => 1, 'kind' => 'prop', 'name' => 'rows'],
            ['file' => $path, 'line' => 2, 'kind' => 'prop', 'name' => 'label'],
        ], $props['matches']);
    }

    public function testTwigFactsKeepSpreadsAndPropDeclarationsSeparateOnDiskAndInBuffers(): void
    {
        $this->fixture->writeFiles([
            'templates/order/dialog.html.twig' => <<<'TWIG'
<twig:Alert type="info" {{ ...attrs|merge({"title": "}}", "label": {value: 1}}) }} />
TWIG,
            'templates/components/Modal.html.twig' => '{% props title %}{{ title }}',
        ]);

        $context = new WorkspaceContext(
            root: $this->workspace->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->workspace->root),
            budget: new Budget(maxSteps: 1000),
            buffers: [
                'templates/new.html.twig' => '<twig:Modal {{ ...attrs }} />',
                'templates/components/Modal.html.twig' => '{% props title, open = false %}{% if title is readable_by_user %}{{ title }}{% endif %}',
            ],
        );
        $model = WorkspaceModel::compose($context, [new TwigFactSource()]);

        self::assertSame([], $model->blindSpots());
        self::assertSame(['title'], $model->nodeOnPlane('component:Modal', Plane::Disk)['props']);
        self::assertSame(['title', 'open'], $model->nodeOnPlane('component:Modal', Plane::Buffer)['props']);
        self::assertCount(1, $model->facts(Plane::Buffer, 'template:new.html.twig', 'uses_component', 'component:Modal'));
        self::assertCount(1, $model->facts(Plane::Disk, 'component:Modal', 'renders', 'template:components/Modal.html.twig'));

        $alert = $model->facts(Plane::Disk, 'template:order/dialog.html.twig', 'uses_component', 'component:Alert');
        self::assertCount(1, $alert);
        self::assertTrue($alert[0]->evidence['self_closing']);
    }

    public function testFilteredLoopsAndNestedEmbedsPreserveNamedTargetsAndDynamicFallbacks(): void
    {
        $this->fixture->writeFiles([
            'templates/orders.html.twig' => <<<'TWIG'
{% for item in items if item.visible %}
    {{ render_sandboxed(context: {title: item.title}, name: 'panel.html.twig', output_strategy: 'html') }}
    {{ include_only(variables: {item}, template: ['row.html.twig', 'fallback.html.twig']) }}
    {{ source(name: 'details.html.twig') }}
    {{ component(name: item.widget ?? 'Card') }}
    {{ path(parameters: {id: item.id}, name: 'order_show') }}
    {{ 'filter.named'|trans({}, locale: 'es', domain: 'orders') }}
    {{ 'filter.positional'|trans({}, 'orders') }}
    {{ 'filter.default'|trans({}, locale: 'fr') }}
    {{ trans(locale: 'es', message: 'function.named', domain: 'orders') }}
    {{ trans('function.positional', {}, 'orders') }}
    {{ trans('function.default', {}, locale: 'fr') }}
{% else %}
    {% component EmptyState %}No orders{% endcomponent %}
{% endfor %}
{% component Panel %}
    {% embed 'frame.html.twig' %}
        {% block heading %}
            {% embed extra ?: 'nav.html.twig' %}
                {% block menu %}{{ path('home') }}{% endblock %}
            {% endembed %}
        {% endblock %}
    {% endembed %}
{% endcomponent %}
TWIG,
        ]);
        $model = WorkspaceModel::compose(new WorkspaceContext(
            root: $this->workspace->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->workspace->root),
            budget: new Budget(maxSteps: 100),
        ), [new TwigFactSource()]);
        $graph = (new SymfonyGraphBuilder())->build($this->workspace->root, []);
        self::assertSame([], $graph['incomplete_files']);
        $source = 'template:orders.html.twig';
        foreach ([
            'includes' => ['template:details.html.twig', 'template:fallback.html.twig', 'template:panel.html.twig', 'template:row.html.twig'],
            'embeds' => ['template:frame.html.twig', 'template:nav.html.twig'],
            'extends' => [],
            'uses_component' => ['component:Card', 'component:EmptyState', 'component:Panel'],
            'references_route' => ['route:home', 'route:order_show'],
            'uses_translation' => [
                'translation:orders:filter.named', 'translation:orders:filter.positional', 'translation:messages:filter.default',
                'translation:orders:function.named', 'translation:orders:function.positional', 'translation:messages:function.default',
            ],
        ] as $relation => $expected) {
            $edges = array_filter($graph['edges'], static fn (array $edge): bool => $source === $edge['from'] && $relation === $edge['kind']);
            self::assertEqualsCanonicalizing($expected, array_column($edges, 'to'), $relation);
            self::assertEqualsCanonicalizing($expected, array_column($model->facts(Plane::Disk, $source, $relation), 'object'), $relation);
        }
        self::assertEqualsCanonicalizing(['uses_component', 'embeds'], array_column($graph['dynamic_edges'], 'kind'));
        self::assertSame(['dynamic_reference', 'dynamic_reference'], array_column($model->blindSpots(), 'kind'));
    }

    public function testTwigComponentTargetsAgreeAcrossGraphAstAndFacts(): void
    {
        $this->fixture->writeFiles([
            'templates/calls.html.twig' => <<<'TWIG'
{% component Modal %}Details{% endcomponent %}
{% component (widget) %}Dynamic{% endcomponent %}
{{ component(name: compact ? 'Card' : 'Table') }}
{{ component(flag ? 'Card' : fallback) }}
TWIG,
        ]);
        $graph = (new SymfonyGraphBuilder())->build($this->workspace->root, []);
        $query = (new AstQuery())->query($this->workspace->root, 'twig', ['kind' => 'component']);
        $model = WorkspaceModel::compose(new WorkspaceContext(
            root: $this->workspace->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->workspace->root),
            budget: new Budget(maxSteps: 100),
        ), [new TwigFactSource()]);

        $expected = ['component:Card', 'component:Card', 'component:Modal', 'component:Table'];
        $uses = array_filter($graph['edges'], static fn (array $e): bool => 'uses_component' === $e['kind']);
        self::assertSame($expected, array_column($uses, 'to'));
        self::assertSame([2, 4], array_column($graph['dynamic_edges'], 'line'));
        self::assertSame(['Modal', 'Card', 'Table', 'Card'], array_column($query['matches'], 'name'));
        $targets = array_column($model->facts(Plane::Disk, relation: 'uses_component'), 'object');
        sort($targets);
        self::assertSame($expected, $targets);
        self::assertSame(['dynamic_reference', 'dynamic_reference'], array_column($model->blindSpots(), 'kind'));
    }
}
