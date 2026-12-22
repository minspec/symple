<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Composer\Util\Filesystem;
use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\Adapter\Observer\PlaneDriftObserver;
use Minspec\Symple\Adapter\Source\CompiledContainerFactSource;
use Minspec\Symple\Adapter\Source\PhpAstFactSource;
use Minspec\Symple\Adapter\Source\YamlConfigFactSource;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Engine\WorkspaceModel;
use Minspec\Symple\Mate\Capabilities;
use Minspec\Symple\Operations;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\Component\Process\Process;

final class IncompleteIntelligenceTest extends TestCase
{
    private PreparedWorkspaceFixture $fixture;
    private Operations $operations;

    protected function setUp(): void
    {
        $root = sys_get_temp_dir().'/symple-intel-coverage-'.bin2hex(random_bytes(8));
        $this->fixture = (new PreparedWorkspaceFixture($root))->writeBaseSkeleton();
        $this->operations = Operations::create();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->removeDirectoryPhp($this->fixture->root());
    }

    public function testImportedRoutesAreBlindSpotsWithoutHidingUnrelatedDrift(): void
    {
        $this->fixture->writeFiles([
            'config/routes.yaml' => <<<'YAML'
controllers: { resource: '../src/Controller/', type: attribute }
live_component: { resource: '@LiveComponentBundle/config/routes.php', prefix: /_components }
customers: { path: /customers }
YAML,
            'config/routes/tools.yml' => <<<'YAML'
when@dev:
    tools:
        resource: '@ToolsBundle/routes.xml'
        prefix: { en: /tools, fr: /outils }
        name_prefix: tools_
YAML,
        ])->publishPrepared(routes: [
            'customers' => ['path' => '/customers'],
            'ux_live_component' => ['path' => '/_components/{_live_component}/{_live_action}'],
            'tools_dashboard' => ['path' => '/outils/dashboard'],
            'deleted' => ['path' => '/_components_old'],
            'legacy_dashboard' => ['path' => '/tools/dashboard'],
        ]);

        $context = new WorkspaceContext(
            root: $this->fixture->root(),
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->fixture->root()),
            budget: new Budget(maxSteps: 100),
            buffers: ['config/routes.yaml' => "customers: { path: /customers }\nall: { resource: '@Other/routes.php' }\n"],
        );
        $model = WorkspaceModel::compose($context, [new CompiledContainerFactSource(), new PhpAstFactSource(), new YamlConfigFactSource()]);
        self::assertNull($model->nodeOnPlane('route:live_component', Plane::Disk));
        self::assertNull($model->nodeOnPlane('route:ux_live_component', Plane::Disk));
        self::assertNotNull($model->nodeOnPlane('route:ux_live_component', Plane::Compiled));

        $result = (new PlaneDriftObserver())->analyze($model, $context->budget);
        self::assertSame(Completeness::Partial, $result->completeness);
        self::assertSame(['route:deleted', 'route:legacy_dashboard'], array_column($result->findings, 'target'));
        self::assertSame('compiled_only', $result->findings[0]->evidence['change']);
        self::assertSame(['route:tools_dashboard', 'route:ux_live_component'], array_column(array_column($result->blindSpots, 'meta'), 'target'));
        self::assertSame('route_import', $result->blindSpots[1]->kind);
        self::assertSame('config/routes.yaml', $result->blindSpots[1]->location);
        self::assertSame('live_component', $result->blindSpots[1]->meta['import']);
        self::assertSame('@LiveComponentBundle/config/routes.php', $result->blindSpots[1]->meta['bundle_resource']);
    }

    public function testUnscopedBundleImportDoesNotHideRemovalOfKnownLocalRoute(): void
    {
        $routes = "home: { path: / }\nexternal: { resource: '@BillingBundle/routes.php' }\n";
        $compiled = $this->fixture->writeFiles(['config/routes.yml' => $routes."checkout: { path: /checkout }\n"])
            ->publishPrepared(routes: [
                'home' => ['path' => '/'],
                'checkout' => ['path' => '/checkout'],
                'billing_invoices' => ['path' => '/invoices'],
            ]);
        // Retain the earlier router with its local YAML declaration evidence.
        $this->fixture->writeFiles(['config/routes.yml' => $routes])->publishPrepared(explicitGraphData: $compiled);

        $context = new WorkspaceContext(
            root: $this->fixture->root(),
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->fixture->root()),
            budget: new Budget(maxSteps: 100),
        );
        $model = WorkspaceModel::compose($context, [new CompiledContainerFactSource(), new YamlConfigFactSource()]);
        $result = (new PlaneDriftObserver())->analyze($model, $context->budget);
        self::assertSame(['route:checkout'], array_column($result->findings, 'target'));
        self::assertSame(Certainty::Proven, $result->findings[0]->certainty);
        self::assertSame('compiled_only', $result->findings[0]->evidence['change']);
        self::assertCount(1, $result->blindSpots);
        self::assertSame('route:billing_invoices', $result->blindSpots[0]->meta['target']);
    }

    public function testOverlayAndDriftExposeImportedRouteUncertainty(): void
    {
        $this->fixture->writeFiles([
            'var/symple/browser-diagnostics.json' => '{"version":1,"responses":[],"requestFailures":[],"pageErrors":[]}',
            'config/routes.yaml' => <<<'YAML'
customers: { path: /customers }
live_component: { resource: '@LiveComponentBundle/config/routes.php', prefix: /_components }
YAML,
        ])->publishPrepared(routes: [
            'customers' => ['path' => '/customers'],
            'ux_live_component' => ['path' => '/_components/{_live_component}/{_live_action}'],
        ]);

        foreach (['drift', 'overlay'] as $action) {
            $data = $this->operations->run('intel', ['project_root' => $this->fixture->root(), 'action' => $action])['data'];
            self::assertFalse($data['complete']);
            self::assertSame('partial', $data['completeness']);
            self::assertNotContains('route:ux_live_component', array_column($data['findings'], 'target'));
            self::assertSame(['route_import'], array_column($data['blind_spots'], 'kind'));
            self::assertSame('route:ux_live_component', $data['blind_spots'][0]['meta']['target']);
            self::assertSame('config/routes.yaml', $data['blind_spots'][0]['location']);
        }
    }

    public function testSimulationQueryAndExplicitTargetsAgreeAcrossCliAndMate(): void
    {
        $this->fixture->writeFiles([
            'templates/customer/list.html.twig' => '{{ path("customer_edit") }}',
            'README.md' => "# Customers\n\nSee `route:customer_edit`.\n",
        ])->publishPrepared(routes: ['customer_edit' => ['path' => '/customers/{id}/edit']]);

        $capabilities = new Capabilities($this->operations, $this->fixture->root());
        $mate = static fn (string $query = '', string $targets = ''): array => ResponseEncoder::decode(
            $capabilities->intel(action: 'simulate', query: $query, targets: $targets),
        )['untrusted_data']['data'];

        $route = 'route:customer_edit';
        $resolved = $this->simulateCli([$route])['data'];
        self::assertSame('completed', $resolved['status']);
        self::assertTrue($resolved['complete']);
        self::assertSame([$route], $resolved['seed_nodes']);
        self::assertSame('medium', $resolved['risk_level']);
        self::assertSame(['template:customer/list.html.twig'], $resolved['impacted_by_layer']['template']);
        self::assertSame($resolved, $this->simulateCli(['--targets='.$route])['data']);
        self::assertSame($resolved, $this->simulateCli(['route:missing', '--targets='.$route])['data']);
        self::assertSame($resolved, $mate(query: $route));
        self::assertSame($resolved, $mate(targets: $route));
        self::assertSame($resolved, $mate(query: 'route:missing', targets: $route));

        $mixed = $this->simulateCli(['--targets='.$route.',component:Modal'], 2)['data'];
        self::assertSame($mixed, $mate(targets: $route.',component:Modal'));
        self::assertSame('incomplete', $mixed['status']);
        self::assertFalse($mixed['complete']);
        self::assertSame(['component:Modal'], $mixed['unresolved_targets']);
        foreach (['seed_nodes', 'risk_level', 'impacted_count', 'impacted_by_layer', 'affected_docs'] as $field) {
            self::assertSame($resolved[$field], $mixed[$field], $field);
        }
    }

    public function testUnresolvedSimulationReportsUnknownRiskAcrossCliAndMate(): void
    {
        $this->fixture->publishPrepared();
        $cli = $this->simulateCli(['component:Modal'], 2);
        self::assertSame('incomplete', $cli['status']);
        self::assertFalse($cli['data']['complete']);
        self::assertSame('unknown', $cli['data']['risk_level']);
        self::assertSame(['component:Modal'], $cli['data']['unresolved_targets']);
        self::assertSame([], $cli['data']['seed_nodes']);
        self::assertSame(0, $cli['data']['impacted_count']);
        self::assertStringContainsString('Risk is unknown', $cli['summary']);

        $mate = new Capabilities($this->operations, $this->fixture->root());
        $result = ResponseEncoder::decode($mate->intel(action: 'simulate', targets: 'component:Modal'))['untrusted_data'];
        self::assertSame('incomplete', $result['status']);
        self::assertSame($cli['data'], $result['data']);
    }

    public function testPartialSimulationRetainsKnownImpactWithoutReportingLowRisk(): void
    {
        $this->fixture->writeFiles([
            'templates/orphan_banner.html.twig' => '<div>Banner</div>',
            'config/packages/security.yaml' => <<<'YAML'
security:
    firewalls:
        main: { pattern: ^/ }
    access_control:
        - { path: ^/admin, roles: ROLE_ADMIN }
YAML,
        ])->publishPrepared(routes: ['admin_dashboard' => ['path' => '/admin', 'method' => 'POST']]);
        $options = ['project_root' => $this->fixture->root(), 'action' => 'simulate'];
        $file = 'templates/orphan_banner.html.twig';
        $resolved = $this->operations->run('intel', $options + ['targets' => $file]);
        self::assertTrue($resolved['data']['complete']);
        self::assertSame('low', $resolved['data']['risk_level']);

        $mixed = $this->operations->run('intel', $options + ['targets' => [$file, 'component:Modal']]);
        self::assertSame('incomplete', $mixed['status']);
        self::assertFalse($mixed['data']['complete']);
        self::assertSame('unknown', $mixed['data']['risk_level']);
        self::assertSame(['component:Modal'], $mixed['data']['unresolved_targets']);
        self::assertSame(['template:orphan_banner.html.twig'], $mixed['data']['seed_nodes']);
        self::assertSame($resolved['data']['impacted_by_layer'], $mixed['data']['impacted_by_layer']);

        $protected = $this->operations->run('intel', $options + ['targets' => 'route:admin_dashboard,templates/missing.html.twig']);
        self::assertSame('incomplete', $protected['status']);
        self::assertSame('critical', $protected['data']['risk_level']);
        self::assertNotEmpty($protected['data']['security_impact']);
        self::assertSame(['templates/missing.html.twig'], $protected['data']['unresolved_targets']);
    }

    /**
     * Exercise real positional arguments and option defaults through the CLI entry point.
     *
     * @param list<string> $args
     *
     * @return array<string, mixed>
     */
    private function simulateCli(array $args, int $exit = 0): array
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/symple', 'intel', 'simulate', ...$args, '--format=json'], $this->fixture->root());
        self::assertSame($exit, $process->run(), $process->getOutput().$process->getErrorOutput());

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
