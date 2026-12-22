<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\ApplicationIntelligence;
use Minspec\Symple\Console\Application;
use Minspec\Symple\EvolutionLedger;
use Minspec\Symple\Mate\Capabilities;
use Minspec\Symple\Operations;
use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class ApplicationIntelligenceTest extends TestCase
{
    private string $directory;
    private string $root;
    private Operations $operations;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/symple-intel-'.bin2hex(random_bytes(8));
        $this->root = $this->directory.'/app';
        mkdir($this->root, 0777, true);
        $this->operations = Operations::create();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testTwentySemanticNodeKindsStaticFactsAndZeroSecretLeakage(): void
    {
        $graph = $this->prepareRichApplication();
        $summary = $this->operations->run('graph', [
            'project_root' => $this->root,
            'action' => 'summary',
        ]);
        self::assertSame('completed', $summary['status']);
        $counts = $summary['data']['counts_by_kind'];

        // All 20 operational semantic node kinds are populated cleanly without regex.
        foreach ([
            'service', 'symbol', 'route', 'template', 'event', 'command', 'message', 'attribute',
            'entity', 'permission', 'form', 'component', 'config', 'parameter',
            'translation', 'stimulus', 'workflow', 'firewall', 'env_var', 'test',
        ] as $kind) {
            self::assertArrayHasKey($kind, $counts, 'Missing semantic graph node kind: '.$kind);
            self::assertGreaterThan(0, $counts[$kind], 'Zero nodes for semantic kind: '.$kind);
        }

        // Security firewall & access_control extracted from security.yaml.
        self::assertArrayHasKey('firewall:main', $graph['nodes']);
        self::assertSame(['ROLE_ADMIN'], $graph['nodes']['route:admin_dashboard']['access_control_roles'] ?? null);

        // Workflow governs entity.
        self::assertArrayHasKey('workflow:order_lifecycle', $graph['nodes']);
        $edges = array_map(static fn (array $e): array => [$e['from'], $e['kind'], $e['to']], $graph['edges']);
        self::assertContains(['workflow:order_lifecycle', 'governs_entity', 'entity:App\\Order\\Entity\\Order'], $edges);
        self::assertContains(['route:admin_dashboard', 'governed_by_firewall', 'firewall:main'], $edges);
        self::assertContains(['template:order/checkout.html.twig', 'uses_stimulus', 'stimulus:checkout'], $edges);
        self::assertContains(['template:order/checkout.html.twig', 'uses_translation', 'translation:messages:checkout.submit'], $edges);
        self::assertContains(['symbol:App\\Order\\OrderService', 'uses_env_var', 'env_var:STRIPE_KEY'], $edges);
        self::assertContains(['test:App\\Tests\\OrderCheckoutTest', 'tests_target', 'symbol:App\\Order\\OrderController'], $edges);

        // Stimulus UX Synapse TypedController detected.
        self::assertTrue($graph['nodes']['stimulus:checkout']['synapse'] ?? false);

        // CSP inline style line recorded on Twig template.
        self::assertNotEmpty($graph['nodes']['template:order/checkout.html.twig']['csp_inline_styles'] ?? []);

        // Stateful property mutation tracked with exact method & line on non-readonly service outside __construct().
        $mutations = $graph['nodes']['symbol:App\\Order\\OrderService']['mutated_properties'] ?? [];
        self::assertArrayHasKey('lastOrderId', $mutations);
        self::assertSame('place', $mutations['lastOrderId'][0]['method'] ?? null);

        // .env template declares STRIPE_KEY (true), NEVER reads .env.local secrets!
        self::assertTrue($graph['nodes']['env_var:STRIPE_KEY']['declared_in_env'] ?? false);
        self::assertFalse($graph['nodes']['env_var:MISSING_WEBHOOK_SECRET']['declared_in_env'] ?? true);
        $rawGraphJson = (string) file_get_contents($this->root.'/.symple/mago/symfony-graph.dev.json');
        self::assertStringNotContainsString('SUPER_SECRET_DO_NOT_LEAK', $rawGraphJson);
    }

    public function testBriefingDomainsKeystonesAndAllTwelveProactiveAnomaliesWithWorkerEscalation(): void
    {
        $this->prepareRichApplication(workerMode: false);

        // Cold-start architectural briefing.
        $briefing = $this->operations->run('intel', [
            'project_root' => $this->root,
            'action' => 'briefing',
        ]);
        self::assertSame('completed', $briefing['status']);
        self::assertTrue($briefing['data']['complete']);
        self::assertSame('8.0.5', $briefing['data']['ecosystem']['symfony_version']);
        self::assertNotEmpty($briefing['data']['domains']);
        self::assertNotEmpty($briefing['data']['keystones']);

        // Bounded-context domain clustering detects Order and Billing domains.
        $domains = $this->operations->run('intel', [
            'project_root' => $this->root,
            'action' => 'domains',
        ]);
        self::assertSame('completed', $domains['status']);
        $domainNames = array_column($domains['data']['domains'], 'name');
        self::assertContains('Order', $domainNames);
        self::assertContains('Billing', $domainNames);

        // Inspect all proactive unasked anomalies.
        $anomalies = $this->operations->run('intel', [
            'project_root' => $this->root,
            'action' => 'anomalies',
            'limit' => 200,
        ]);
        self::assertSame('completed', $anomalies['status']);
        $items = $anomalies['data']['anomalies'];
        $categories = array_unique(array_column($items, 'category'));

        foreach ([
            'unprotected_mutating_route',
            'stateful_service_mutation',
            'unhandled_message',
            'dead_event',
            'broken_reference',
            'orphan_surface',
            'doc_drift',
            'dependency_cycle',
            'csp_inline_style',
            'env_var_undeclared',
            'domain_boundary_violation',
        ] as $expectedCategory) {
            self::assertContains($expectedCategory, $categories, 'Expected anomaly detector did not fire: '.$expectedCategory);
        }

        // Without FrankenPHP/Messenger worker runtime, stateful_service_mutation is medium.
        $statefulNormal = array_values(array_filter(
            $items,
            static fn (array $a): bool => 'stateful_service_mutation' === $a['category'] && str_contains((string) $a['target'], 'OrderService'),
        ));
        self::assertNotEmpty($statefulNormal);
        self::assertSame('medium', $statefulNormal[0]['severity']);

        // Protected route admin_dashboard must NOT be flagged as unprotected_mutating_route.
        $unprotectedTargets = array_column(
            array_filter($items, static fn (array $a): bool => 'unprotected_mutating_route' === $a['category']),
            'target',
        );
        self::assertContains('route:order_submit', $unprotectedTargets);
        self::assertNotContains('route:admin_dashboard', $unprotectedTargets);

        // Enable FrankenPHP worker runtime in installed.json -> stateful_service_mutation escalates to HIGH!
        $this->prepareRichApplication(workerMode: true);
        $workerAnomalies = $this->operations->run('intel', [
            'project_root' => $this->root,
            'action' => 'anomalies',
            'category' => 'stateful_service_mutation',
        ]);
        self::assertSame('completed', $workerAnomalies['status']);
        self::assertNotEmpty($workerAnomalies['data']['anomalies']);
        self::assertSame('high', $workerAnomalies['data']['anomalies'][0]['severity']);
    }

    public function testExecutionTracePreFlightSimulationAndExactRequiredTests(): void
    {
        $this->prepareRichApplication();

        // Full multi-layer execution trace from route:order_submit.
        $trace = $this->operations->run('intel', [
            'project_root' => $this->root,
            'action' => 'trace',
            'query' => 'route:order_submit',
            'depth' => 6,
        ]);
        self::assertSame('completed', $trace['status']);
        self::assertTrue($trace['data']['found']);
        self::assertSame('route:order_submit', $trace['data']['root']['id']);
        $layers = $trace['data']['layers'];
        self::assertArrayHasKey('firewall', $layers);
        self::assertContains('firewall:main', array_column($layers['firewall'], 'id'));
        self::assertArrayHasKey('template', $layers);
        self::assertArrayHasKey('stimulus', $layers);
        self::assertArrayHasKey('translation', $layers);
        self::assertArrayHasKey('test', $layers);
        self::assertNotEmpty($trace['data']['doc_references']);

        // Pre-flight change simulation accepting BOTH a file path and a semantic node ID!
        $sim = $this->operations->run('intel', [
            'project_root' => $this->root,
            'action' => 'simulate',
            'targets' => 'src/Order/OrderService.php,template:order/checkout.html.twig',
            'depth' => 4,
        ]);
        self::assertSame('completed', $sim['status']);
        self::assertContains('symbol:App\\Order\\OrderService', $sim['data']['seed_nodes']);
        self::assertContains('template:order/checkout.html.twig', $sim['data']['seed_nodes']);
        self::assertContains($sim['data']['risk_level'], ['low', 'medium', 'high', 'critical']);

        // Exact required test covering OrderController is automatically identified!
        $testFiles = array_column($sim['data']['required_tests'], 'file');
        self::assertContains('tests/OrderCheckoutTest.php', $testFiles);
        self::assertNotEmpty($sim['data']['affected_docs']);
    }

    public function testOverlayAndDriftExposeImportedRouteUncertainty(): void
    {
        (new PreparedWorkspaceFixture($this->root))->writeBaseSkeleton()->writeFiles([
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
            $data = $this->operations->run('intel', ['project_root' => $this->root, 'action' => $action])['data'];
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
        (new PreparedWorkspaceFixture($this->root))->writeBaseSkeleton()->writeFiles([
            'templates/customer/list.html.twig' => '{{ path("customer_edit") }}',
            'README.md' => "# Customers\n\nSee `route:customer_edit`.\n",
        ])->publishPrepared(routes: ['customer_edit' => ['path' => '/customers/{id}/edit']]);

        $cli = function (array $args, int $exit = 0): array {
            $process = new Process([PHP_BINARY, dirname(__DIR__).'/bin/symple', 'intel', 'simulate', ...$args, '--format=json'], $this->root);
            self::assertSame($exit, $process->run(), $process->getOutput().$process->getErrorOutput());

            return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR)['data'];
        };
        $capabilities = new Capabilities($this->operations, $this->root);
        $mate = static fn (string $query = '', string $targets = ''): array => ResponseEncoder::decode(
            $capabilities->intel(action: 'simulate', query: $query, targets: $targets),
        )['untrusted_data']['data'];

        $route = 'route:customer_edit';
        $resolved = $cli([$route]);
        self::assertSame('completed', $resolved['status']);
        self::assertTrue($resolved['complete']);
        self::assertSame([$route], $resolved['seed_nodes']);
        self::assertSame('medium', $resolved['risk_level']);
        self::assertSame(['template:customer/list.html.twig'], $resolved['impacted_by_layer']['template']);
        self::assertSame($resolved, $cli(['--targets='.$route]));
        self::assertSame($resolved, $cli(['route:missing', '--targets='.$route]));
        self::assertSame($resolved, $mate(query: $route));
        self::assertSame($resolved, $mate(targets: $route));
        self::assertSame($resolved, $mate(query: 'route:missing', targets: $route));

        $mixed = $cli(['--targets='.$route.',component:Modal'], 2);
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
        $this->prepareRichApplication();
        $tester = new CommandTester((new Application($this->operations))->find('intel'));
        $exitCode = $tester->execute([
            'action' => 'simulate',
            'query' => 'component:Modal',
            '--format' => 'json',
            '--project-root' => $this->root,
        ]);
        self::assertSame(2, $exitCode);
        $cli = json_decode($tester->getDisplay(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('incomplete', $cli['status']);
        self::assertFalse($cli['data']['complete']);
        self::assertSame('unknown', $cli['data']['risk_level']);
        self::assertSame(['component:Modal'], $cli['data']['unresolved_targets']);
        self::assertSame([], $cli['data']['seed_nodes']);
        self::assertSame(0, $cli['data']['impacted_count']);
        self::assertStringContainsString('Risk is unknown', $cli['summary']);

        $mate = new Capabilities($this->operations, $this->root);
        $result = ResponseEncoder::decode($mate->intel(action: 'simulate', targets: 'component:Modal'))['untrusted_data'];
        self::assertSame('incomplete', $result['status']);
        self::assertSame($cli['data'], $result['data']);
    }

    public function testPartialSimulationRetainsKnownImpactWithoutReportingLowRisk(): void
    {
        $this->prepareRichApplication();
        $options = ['project_root' => $this->root, 'action' => 'simulate'];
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

    public function testEvolutionLedgerRecordsDeltasResolvesAnomaliesAndDeduplicates(): void
    {
        $graph1 = $this->prepareRichApplication();
        $intel = new ApplicationIntelligence();
        $ledger = new EvolutionLedger();

        $eco1 = $intel->detectEcosystem($this->root);
        $anomalies1 = $intel->detectAnomalies($this->root, '.symple', $graph1, $eco1);
        $sha1 = hash('sha256', PreparationSnapshot::json($graph1));
        $entry1 = $ledger->record($this->root, '.symple', str_repeat('1', 32), $sha1, $graph1, $eco1, $anomalies1);
        self::assertNull($entry1['delta']);

        // Back-to-back identical snapshot deduplicates cleanly.
        $ledger->record($this->root, '.symple', str_repeat('2', 32), $sha1, $graph1, $eco1, $anomalies1);
        $hist1 = $this->operations->run('intel', ['project_root' => $this->root, 'action' => 'evolution']);
        self::assertSame(1, $hist1['data']['total_snapshots']);

        // Fix the unprotected route + add FrankenPHP runtime, then record snapshot 2!
        $graph2 = $graph1;
        $graph2['nodes']['route:order_submit']['access_control_roles'] = ['ROLE_USER'];
        $graph2['nodes']['route:order_receipt'] = [
            'id' => 'route:order_receipt',
            'kind' => 'route',
            'name' => 'order_receipt',
            'path' => '/order/receipt',
            'methods' => ['GET'],
        ];
        $this->writeInstalledPackages(workerMode: true);
        $eco2 = $intel->detectEcosystem($this->root);
        $anomalies2 = $intel->detectAnomalies($this->root, '.symple', $graph2, $eco2);
        $sha2 = hash('sha256', PreparationSnapshot::json($graph2));
        $ledger->record($this->root, '.symple', str_repeat('3', 32), $sha2, $graph2, $eco2, $anomalies2);

        $hist2 = $this->operations->run('intel', ['project_root' => $this->root, 'action' => 'evolution']);
        self::assertSame('completed', $hist2['status']);
        self::assertSame(2, $hist2['data']['total_snapshots']);
        $delta = $hist2['data']['latest_delta'];
        self::assertIsArray($delta);
        self::assertContains('route:order_receipt', $delta['added_nodes']);
        self::assertContains('unprotected_mutating_route:high:route:order_submit', $delta['resolved_anomalies']);
        self::assertContains('runtime/frankenphp-symfony', array_column($delta['ecosystem_changes'], 'package'));
        self::assertNotNull($hist2['data']['trajectory']);
    }

    public function testInvariantsGateAndCliMateParity(): void
    {
        $this->prepareRichApplication();

        // CLI `symple intel invariants --check` exits 2 (incomplete) when domain invariant fails!
        $cli = new Application($this->operations);
        $tester = new CommandTester($cli->find('intel'));
        $exitCode = $tester->execute([
            'action' => 'invariants',
            '--check' => true,
            '--format' => 'json',
            '--project-root' => $this->root,
        ]);
        self::assertSame(2, $exitCode);
        $payload = json_decode($tester->getDisplay(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('incomplete', $payload['status']);
        self::assertFalse($payload['data']['complete']);
        self::assertNotEmpty($payload['data']['violations']);

        // Mate `symple_intel` returns identical data structure.
        $capabilities = new Capabilities($this->operations, $this->root);
        $mateRaw = $capabilities->intel(action: 'invariants', check: true);
        $mateDecoded = ResponseEncoder::decode($mateRaw);
        self::assertSame('incomplete', $mateDecoded['untrusted_data']['status']);
        self::assertSame($payload['data']['violations'], $mateDecoded['untrusted_data']['data']['violations']);

        // Relax invariants.json so no rule is violated -> exit 0!
        file_put_contents($this->root.'/.symple/mago/invariants.json', json_encode([
            'domain_boundaries' => [],
            'forbid_anomalies' => [],
            'forbid_severities' => [],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $passExit = $tester->execute([
            'action' => 'invariants',
            '--check' => true,
            '--format' => 'json',
            '--project-root' => $this->root,
        ]);
        self::assertSame(0, $passExit);
        $passPayload = json_decode($tester->getDisplay(), true, 64, JSON_THROW_ON_ERROR);
        self::assertTrue($passPayload['data']['complete']);
        self::assertSame(0, $passPayload['data']['violations_count']);
    }

    public function testPreparationFreshnessInvalidatesWhenTranslationsOrStimulusControllersChange(): void
    {
        $this->prepareRichApplication();
        $snapshot = new PreparationSnapshot();
        self::assertTrue($snapshot->readiness($this->root)['fresh']);

        // Editing a translation file must mark preparation stale.
        $translationFile = $this->root.'/translations/messages.en.yaml';
        $originalTranslation = (string) file_get_contents($translationFile);
        file_put_contents($translationFile, $originalTranslation."  cancel: Cancel order\n");
        $afterTranslation = $snapshot->readiness($this->root);
        self::assertFalse($afterTranslation['fresh']);
        self::assertSame('stale', $afterTranslation['state']);

        // Restoring the translation returns to fresh.
        file_put_contents($translationFile, $originalTranslation);
        self::assertTrue($snapshot->readiness($this->root)['fresh']);

        // Deleting a Stimulus controller must also mark preparation stale.
        unlink($this->root.'/assets/controllers/unused_widget_controller.js');
        $afterController = $snapshot->readiness($this->root);
        self::assertFalse($afterController['fresh']);
        self::assertSame('stale', $afterController['state']);
    }

    public function testPreparationFreshnessTracksEnvTemplateKeysOnlyAndRejectsNegativeMateIntelArgs(): void
    {
        $this->prepareRichApplication();
        $snapshot = new PreparationSnapshot();
        self::assertTrue($snapshot->readiness($this->root)['fresh']);

        $envPath = $this->root.'/.env';
        $originalEnv = (string) file_get_contents($envPath);

        // 1. Value-only change in .env MUST remain fresh (values are never hashed).
        file_put_contents($envPath, "APP_ENV=dev\nSTRIPE_KEY=pk_test_rotated_value\n");
        self::assertTrue($snapshot->readiness($this->root)['fresh'], 'Value-only change in .env must not invalidate preparation.');

        // 2. Editing .env.local MUST remain fresh (local secrets are never inspected).
        file_put_contents($this->root.'/.env.local', "STRIPE_KEY=ANOTHER_SECRET\nNEW_LOCAL_ONLY_KEY=secret\n");
        self::assertTrue($snapshot->readiness($this->root)['fresh'], '.env.local changes must remain excluded.');

        // 3. Adding a new key declaration in .env MUST mark preparation stale.
        file_put_contents($envPath, "APP_ENV=dev\nSTRIPE_KEY=pk_test_rotated_value\nMISSING_WEBHOOK_SECRET=placeholder\n");
        $afterAdd = $snapshot->readiness($this->root);
        self::assertFalse($afterAdd['fresh'], 'Adding a key declaration to .env must invalidate preparation freshness.');
        self::assertSame('stale', $afterAdd['state']);

        // 4. Removing a declared key from .env MUST also mark preparation stale.
        file_put_contents($envPath, "APP_ENV=dev\n");
        $afterRemove = $snapshot->readiness($this->root);
        self::assertFalse($afterRemove['fresh'], 'Removing a key declaration from .env must invalidate preparation freshness.');
        self::assertSame('stale', $afterRemove['state']);

        // 5. Restoring the exact key set returns to fresh even with a different value.
        file_put_contents($envPath, "APP_ENV=dev\nSTRIPE_KEY=different_placeholder\n");
        self::assertTrue($snapshot->readiness($this->root)['fresh']);

        // 6. Negative depth or negative limit via Mate symple_intel MUST fail with invalid_input.
        $mate = new Capabilities($this->operations, $this->root);
        $negDepth = ResponseEncoder::decode($mate->intel(action: 'trace', query: 'route:order_submit', depth: -1))['untrusted_data'];
        self::assertSame('failed', $negDepth['status'], 'Mate symple_intel must reject negative depth.');
        self::assertSame('invalid_input', $negDepth['error']['type']);

        $negLimit = ResponseEncoder::decode($mate->intel(action: 'anomalies', limit: -1))['untrusted_data'];
        self::assertSame('failed', $negLimit['status'], 'Mate symple_intel must reject negative limit.');
        self::assertSame('invalid_input', $negLimit['error']['type']);
    }

    /** @return array<string, mixed> */
    private function prepareRichApplication(bool $workerMode = false): array
    {
        $files = [
            'composer.json' => json_encode([
                'name' => 'acme/shop',
                'autoload' => ['psr-4' => ['App\\' => 'src/']],
                'autoload-dev' => ['psr-4' => ['App\\Tests\\' => 'tests/']],
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n",
            'composer.lock' => "{}\n",
            'bin/console' => "#!/usr/bin/env php\n<?php\n",
            'mago.toml' => "extends = [\".symple/mago/config.toml\"]\n",
            '.env' => "APP_ENV=dev\nSTRIPE_KEY=pk_test_placeholder\n",
            '.env.local' => "STRIPE_KEY=SUPER_SECRET_DO_NOT_LEAK\nMISSING_WEBHOOK_SECRET=SUPER_SECRET_DO_NOT_LEAK\n",
            'vendor/autoload.php' => "<?php\n",
            'vendor/carthage-software/mago/composer/src/Sdk/Worker.php' => "<?php\n",
            'vendor/byte-kitsune/mago-symfony-wiring/src/Extension.php' => "<?php\n",
            'vendor/byte-kitsune/mago-symfony-wiring/bin/create-container-reference.php' => "<?php\n",
            'config/packages/security.yaml' => <<<'YAML'
security:
  firewalls:
    main:
      pattern: ^/
      stateless: false
  access_control:
    - { path: ^/admin, roles: ROLE_ADMIN }
YAML,
            'config/packages/workflow.yaml' => <<<'YAML'
framework:
  workflows:
    order_lifecycle:
      type: state_machine
      supports:
        - App\Order\Entity\Order
      places: [draft, submitted, paid]
YAML,
            'config/services.yaml' => <<<'YAML'
parameters:
  app.order_limit: 25
services:
  App\Order\OrderService:
    arguments:
      $limit: '%app.order_limit%'
YAML,
            'translations/messages.en.yaml' => "checkout:\n  submit: Place order\n",
            'assets/controllers/checkout_controller.ts' => "import { TypedController } from '@ux-synapse/core';\nexport default class extends TypedController {}\n",
            'assets/controllers/unused_widget_controller.js' => "import { Controller } from '@hotwired/stimulus';\nexport default class extends Controller {}\n",
            'templates/base.html.twig' => "<!doctype html><html><body>{% block body %}{% endblock %}</body></html>\n",
            'templates/order/checkout.html.twig' => <<<'TWIG'
{% extends 'base.html.twig' %}
{% block body %}
<div {{ stimulus_controller('checkout') }} style="color: red;">
    {{ 'checkout.submit'|trans }}
    {{ 'checkout.missing_key'|trans }}
    <a href="{{ path('route_does_not_exist') }}">Broken</a>
</div>
{% endblock %}
TWIG,
            'templates/orphan_banner.html.twig' => "<div>Nobody renders me</div>\n",
            'README.md' => <<<'MD'
# Acme Shop

## Checkout Flow

See `route:order_submit`, `symbol:App\Order\OrderService`, and stale `route:deleted_legacy_route`.
Broken link: [Missing Guide](docs/MISSING.md).
MD,
            'src/Order/Entity/Order.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Order\Entity;
use Doctrine\ORM\Mapping as ORM;
#[ORM\Entity]
class Order
{
    #[ORM\Id]
    public int $id = 1;
}
PHP,
            'src/Order/Form/OrderType.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Order\Form;
use Symfony\Component\Form\AbstractType;
class OrderType extends AbstractType {}
PHP,
            'src/Order/Component/OrderSummary.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Order\Component;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
#[AsTwigComponent('OrderSummary')]
final class OrderSummary {}
PHP,
            'src/Order/Message/SendInvoice.php' => "<?php\nnamespace App\\Order\\Message;\nfinal class SendInvoice {}\n",
            'src/Order/Message/UnhandledJob.php' => "<?php\nnamespace App\\Order\\Message;\nfinal class UnhandledJob {}\n",
            'src/Order/Handler/SendInvoiceHandler.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Order\Handler;
use App\Order\Message\SendInvoice;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
#[AsMessageHandler]
final class SendInvoiceHandler
{
    public function __invoke(SendInvoice $message): void {}
}
PHP,
            'src/Order/Event/OrderCancelledEvent.php' => "<?php\nnamespace App\\Order\\Event;\nfinal class OrderCancelledEvent {}\n",
            'src/Order/Command/ReconcileCommand.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Order\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
#[AsCommand('app:reconcile')]
final class ReconcileCommand extends Command {}
PHP,
            'src/Billing/BillingLedger.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Billing;
use App\Order\CyclePartner;
final class BillingLedger
{
    public function __construct(private readonly CyclePartner $partner) {}
}
PHP,
            'src/Order/CyclePartner.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Order;
use App\Billing\BillingLedger;
final class CyclePartner
{
    public function __construct(private readonly BillingLedger $ledger) {}
}
PHP,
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
            'tests/OrderCheckoutTest.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Tests;
use App\Order\OrderController;
use PHPUnit\Framework\TestCase;
final class OrderCheckoutTest extends TestCase
{
    public function testCheckout(): void
    {
        self::assertTrue(class_exists(OrderController::class));
    }
}
PHP,
        ];

        $fixture = (new PreparedWorkspaceFixture($this->root))->writeFiles($files);
        $this->writeInstalledPackages($workerMode);

        $paths = PreparationSnapshot::pathsFor();
        // Define an architectural invariant forbidding Order -> Billing coupling!
        $fixture->writeFiles([
            $paths['invariants'] => json_encode([
                'domain_boundaries' => [
                    'Order' => ['forbid' => ['Billing']],
                ],
                'forbid_anomalies' => ['unprotected_mutating_route'],
                'forbid_severities' => [],
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n",
        ]);

        $container = [
            'definitions' => [
                'App\\Order\\OrderController' => ['class' => 'App\\Order\\OrderController', 'arguments' => ['App\\Order\\OrderService'], 'tags' => []],
                'App\\Order\\OrderService' => ['class' => 'App\\Order\\OrderService', 'arguments' => ['App\\Billing\\BillingLedger'], 'tags' => []],
                'App\\Billing\\BillingLedger' => ['class' => 'App\\Billing\\BillingLedger', 'arguments' => ['App\\Order\\CyclePartner'], 'tags' => []],
                'App\\Order\\CyclePartner' => ['class' => 'App\\Order\\CyclePartner', 'arguments' => ['App\\Billing\\BillingLedger'], 'tags' => []],
                'App\\Order\\Command\\ReconcileCommand' => ['class' => 'App\\Order\\Command\\ReconcileCommand', 'arguments' => [], 'tags' => ['console.command' => [['command' => 'app:reconcile']]]],
            ],
            'aliases' => [],
        ];
        $routes = [
            'order_submit' => ['path' => '/order/submit', 'method' => 'POST', 'defaults' => ['_controller' => 'App\\Order\\OrderController::submit']],
            'admin_dashboard' => ['path' => '/admin', 'method' => 'POST', 'defaults' => ['_controller' => 'App\\Order\\OrderController::admin']],
        ];
        $messenger = [
            'messenger.bus.default' => [
                'messages' => [
                    'App\\Order\\Message\\SendInvoice' => ['App\\Order\\Handler\\SendInvoiceHandler'],
                ],
            ],
        ];

        $graphData = $fixture->publishPrepared(
            container: $container,
            publishGraph: true,
            routes: $routes,
            events: [],
            messenger: $messenger,
            twigDebug: [],
            preparationId: str_repeat('e', 32),
        );
        self::assertIsArray($graphData);

        return $graphData;
    }

    private function writeInstalledPackages(bool $workerMode): void
    {
        $extra = [
            ['name' => 'symfony/framework-bundle', 'version' => '8.0.5'],
            ['name' => 'symfony/security-bundle', 'version' => '8.0.5'],
            ['name' => 'symfony/twig-bundle', 'version' => '8.0.5'],
            ['name' => 'doctrine/orm', 'version' => '3.3.0'],
        ];
        if ($workerMode) {
            $extra[] = ['name' => 'runtime/frankenphp-symfony', 'version' => '0.2.0'];
        }
        (new PreparedWorkspaceFixture($this->root))->writeInstalledPackages($extra);
    }
}
