<?php

declare(strict_types=1);

namespace Minspec\Symple;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\Adapter\Observer\CoverageStrengthObserver;
use Minspec\Symple\Adapter\Observer\PlaneDriftObserver;
use Minspec\Symple\Adapter\Observer\SecurityObserver;
use Minspec\Symple\Adapter\Observer\WiringIntegrityObserver;
use Minspec\Symple\Adapter\Observer\WorkerSafetyObserver;
use Minspec\Symple\Adapter\Source\AssetsAndTranslationsFactSource;
use Minspec\Symple\Adapter\Source\CompiledContainerFactSource;
use Minspec\Symple\Adapter\Source\MarkdownDocsFactSource;
use Minspec\Symple\Adapter\Source\PhpAstFactSource;
use Minspec\Symple\Adapter\Source\RuntimeBrowserFactSource;
use Minspec\Symple\Adapter\Source\TwigFactSource;
use Minspec\Symple\Adapter\Source\YamlConfigFactSource;
use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Finding;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Engine\CalibrationHarness;
use Minspec\Symple\Engine\WorkspaceModel;
use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\Preparation\ProjectPath;

/**
 * Proactive Whole-Application Intelligence Engine.
 *
 * Unifies Symple's 20-kind compiled semantic graph, live Markdown docs AST,
 * Composer ecosystem inventory, optional runtime browser diagnostics, temporal
 * evolution ledger, architectural invariants, and multi-plane WorkspaceModel
 * overlays/drift/calibration across Buffer, Disk, Compiled, and Runtime planes.
 */
final class ApplicationIntelligence
{
    public const VALID_ACTIONS = ['briefing', 'anomalies', 'domains', 'trace', 'simulate', 'evolution', 'invariants', 'overlay', 'drift', 'calibrate'];
    private const BUILTIN_EVENT_PREFIXES = ['kernel.', 'console.', 'workflow.', 'security.', 'mailer.', 'messenger.', 'scheduler.', 'debug.'];
    private const MUTATING_HTTP_METHODS = ['POST' => true, 'PUT' => true, 'PATCH' => true, 'DELETE' => true];
    private const ECOSYSTEM_WATCH_PACKAGES = [
        'symfony/framework-bundle',
        'symfony/security-bundle',
        'symfony/twig-bundle',
        'symfony/messenger',
        'symfony/workflow',
        'symfony/asset-mapper',
        'symfony/ux-live-component',
        'symfony/ux-twig-component',
        'symfony/ux-turbo',
        'symfony/ux-stimulus',
        'symfony/ux-toolkit',
        'symfony/ux-css',
        'symfony/ux-upload',
        'symfony/ai-mate',
        'symfony/ai-mate-composer-plugin',
        'symfony/mcp-bundle',
        'doctrine/orm',
        'runtime/frankenphp-symfony',
        'baldinof/roadrunner-bundle',
        'spiral/roadrunner',
        'swoole/ide-helper',
        'playwright-php/playwright',
        'playwright-php/playwright-symfony',
        'zenstruck/foundry',
        'zenstruck/browser',
        'carthage-software/mago',
        'byte-kitsune/mago-symfony-wiring',
        'byte-kitsune/mago-architecture-graph',
        'byte-kitsune/mago-doctrine-query-budget',
        'twigstan/twigstan',
    ];

    private readonly PreparationSnapshot $snapshot;
    private readonly DocsIndex $docsIndex;
    private readonly EvolutionLedger $evolutionLedger;
    private readonly BrowserDiagnostics $browserDiagnostics;

    public function __construct(
        private readonly ProjectInspector $inspector = new ProjectInspector(),
        ?DocsIndex $docsIndex = null,
        ?EvolutionLedger $evolutionLedger = null,
        ?BrowserDiagnostics $browserDiagnostics = null,
    ) {
        $this->snapshot = new PreparationSnapshot();
        $this->docsIndex = $docsIndex ?? new DocsIndex($inspector);
        $this->evolutionLedger = $evolutionLedger ?? new EvolutionLedger();
        $this->browserDiagnostics = $browserDiagnostics ?? new BrowserDiagnostics($inspector);
    }

    /**
     * Unified dispatcher for CLI (`symple intel`), Mate (`symple_intel`), and Serena (`s.intel`).
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function query(string $directory, string $action = 'briefing', array $options = []): array
    {
        $action = strtolower(trim($action));
        if ('' === $action) {
            $action = 'briefing';
        }
        if (!in_array($action, self::VALID_ACTIONS, true)) {
            throw new \InvalidArgumentException('Intelligence action must be one of: '.implode(', ', self::VALID_ACTIONS).'.');
        }

        $root = $this->inspector->root($directory);
        $layout = $this->snapshot->layout($root);
        $paths = PreparationSnapshot::pathsFor($layout['state_dir']);

        if ('evolution' === $action) {
            $limit = $this->validatedLimit($options['limit'] ?? 10, 100);
            $history = $this->evolutionLedger->history($root, $layout['state_dir'], $limit);

            return [
                'status' => 'completed',
                'summary' => sprintf('Evolution ledger contains %d snapshot(s) (showing %d).', $history['total_snapshots'], $history['showing']),
                'action' => 'evolution',
                'complete' => true,
            ] + $history;
        }

        if (in_array($action, ['overlay', 'drift', 'calibrate'], true)) {
            $buffers = $this->parseBuffersOption($options['buffers'] ?? '');
            $ecosystem = $this->detectEcosystem($root);

            return match ($action) {
                'overlay' => $this->overlayResult($root, $layout['state_dir'], $buffers, $ecosystem),
                'drift' => $this->driftResult($root, $layout['state_dir'], $buffers),
                'calibrate' => $this->calibrateResult($root, $layout['state_dir'], $buffers, $ecosystem),
            };
        }

        $loaded = $this->loadFreshGraph($root, $paths['graph']);
        if (null === $loaded) {
            return [
                'status' => 'incomplete',
                'summary' => 'Symfony semantic graph is not prepared or stale. Run vendor/bin/symple prepare --trust-project-code.',
                'action' => $action,
                'complete' => false,
                'preparation_generation' => null,
            ];
        }

        [$graph, $generation] = $loaded;
        $ecosystem = $this->detectEcosystem($root);

        return match ($action) {
            'briefing' => $this->briefing($root, $layout['state_dir'], $graph, $generation, $ecosystem),
            'anomalies' => $this->anomaliesResult(
                $root,
                $layout['state_dir'],
                $graph,
                $generation,
                $ecosystem,
                strtolower(trim((string) ($options['severity'] ?? ''))),
                strtolower(trim((string) ($options['category'] ?? ''))),
                $this->validatedLimit($options['limit'] ?? 50, 200),
            ),
            'domains' => $this->domainsResult($graph, $generation),
            'trace' => $this->traceResult(
                $root,
                $graph,
                $generation,
                trim((string) ($options['query'] ?? '')),
                $this->validatedDepth($options['depth'] ?? 6),
            ),
            'simulate' => $this->simulateResult(
                $root,
                $layout['state_dir'],
                $graph,
                $generation,
                $ecosystem,
                $this->parseTargets($options['targets'] ?? '') ?: $this->parseTargets($options['query'] ?? ''),
                $this->validatedDepth($options['depth'] ?? 3),
            ),
            'invariants' => $this->invariantsResult(
                $root,
                $layout['state_dir'],
                $graph,
                $generation,
                $ecosystem,
                true === ($options['check'] ?? false),
            ),
        };
    }

    /**
     * Detect installed ecosystem packages and auto-adapted intelligence profile.
     * Public so SymfonyPreparation can snapshot ecosystem state into EvolutionLedger.
     *
     * @return array<string, mixed>
     */
    public function detectEcosystem(string $root): array
    {
        $installed = [];
        try {
            $vendor = $this->snapshot->vendorDirectory($root);
            $metaPath = $root.'/'.$vendor.'/composer/installed.json';
            if (is_file($metaPath) && !is_link($metaPath) && is_readable($metaPath)) {
                $raw = json_decode((string) file_get_contents($metaPath), true, 128, JSON_THROW_ON_ERROR);
                $packages = is_array($raw['packages'] ?? null) ? $raw['packages'] : (is_array($raw) ? $raw : []);
                foreach ($packages as $pkg) {
                    if (is_array($pkg) && is_string($pkg['name'] ?? null)) {
                        $installed[$pkg['name']] = ltrim((string) ($pkg['version'] ?? ''), 'v');
                    }
                }
            }
        } catch (\Throwable) {
            // Best-effort when vendor metadata is absent in synthetic fixtures.
        }

        $detected = [];
        foreach (self::ECOSYSTEM_WATCH_PACKAGES as $name) {
            if (isset($installed[$name])) {
                $detected[$name] = $installed[$name];
            }
        }
        ksort($detected, SORT_STRING);

        $workerMode = isset($detected['runtime/frankenphp-symfony'])
            || isset($detected['baldinof/roadrunner-bundle'])
            || isset($detected['spiral/roadrunner'])
            || isset($detected['swoole/ide-helper'])
            || isset($detected['symfony/messenger']);

        $advisories = [];
        if ($workerMode) {
            $advisories[] = 'Long-running worker/Messenger runtime detected: stateful service property mutations are escalated to HIGH severity.';
        }
        if (isset($detected['symfony/ai-mate-composer-plugin'])) {
            $advisories[] = 'Legacy symfony/ai-mate-composer-plugin detected; upstream Symfony AI Mate is migrating discovery to Flex recipes / bin/mate.php.';
        }
        if (isset($detected['doctrine/orm']) && !isset($detected['byte-kitsune/mago-doctrine-query-budget'])) {
            $advisories[] = 'Doctrine ORM detected; byte-kitsune/mago-doctrine-query-budget can add static per-entrypoint DB query-bound estimation.';
        }

        return [
            'symfony_version' => $detected['symfony/framework-bundle'] ?? null,
            'detected_packages' => [] === $detected ? new \stdClass() : $detected,
            'capabilities' => [
                'http_twig' => isset($detected['symfony/twig-bundle']),
                'security' => isset($detected['symfony/security-bundle']),
                'doctrine_orm' => isset($detected['doctrine/orm']),
                'messenger' => isset($detected['symfony/messenger']),
                'workflow' => isset($detected['symfony/workflow']),
                'ux_live_component' => isset($detected['symfony/ux-live-component']),
                'ux_twig_component' => isset($detected['symfony/ux-twig-component']),
                'ux_stimulus' => isset($detected['symfony/ux-stimulus']),
                'ux_css' => isset($detected['symfony/ux-css']),
                'playwright_php' => isset($detected['playwright-php/playwright']),
                'worker_mode_runtime' => $workerMode,
                'mago_wiring' => isset($detected['byte-kitsune/mago-symfony-wiring']),
                'mago_architecture_graph' => isset($detected['byte-kitsune/mago-architecture-graph']),
                'mago_doctrine_query_budget' => isset($detected['byte-kitsune/mago-doctrine-query-budget']),
                'twigstan' => isset($detected['twigstan/twigstan']),
            ],
            'advisories' => $advisories,
        ];
    }

    /**
     * Compute all 12 cross-plane proactive anomalies (plus invariant checks).
     * Public so SymfonyPreparation can record anomaly fingerprints into EvolutionLedger.
     *
     * @param array<string, mixed> $graph
     * @param array<string, mixed> $ecosystem
     *
     * @return list<array<string, mixed>>
     */
    public function detectAnomalies(string $root, string $stateDir, array $graph, array $ecosystem): array
    {
        /** @var array<string, array<string, mixed>> $nodes */
        $nodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];
        /** @var list<array<string, mixed>> $edges */
        $edges = is_array($graph['edges'] ?? null) ? $graph['edges'] : [];
        $dynamicEdges = is_array($graph['dynamic_edges'] ?? null) ? $graph['dynamic_edges'] : [];
        $incompleteFiles = is_array($graph['incomplete_files'] ?? null) ? $graph['incomplete_files'] : [];
        $sources = is_array($graph['sources'] ?? null) ? $graph['sources'] : [];
        $workerMode = true === ($ecosystem['capabilities']['worker_mode_runtime'] ?? false);

        [$outByNode, $inByNode] = $this->buildAdjacency($edges);
        $anomalies = [];

        // A1. Security blind spots: mutating HTTP routes without #[IsGranted] or access_control role.
        $hasSecurityConfig = false;
        foreach ($nodes as $n) {
            if (($n['kind'] ?? null) === 'firewall') {
                $hasSecurityConfig = true;
                break;
            }
        }
        foreach ($nodes as $id => $node) {
            if (($node['kind'] ?? null) !== 'route') {
                continue;
            }
            $name = (string) ($node['name'] ?? '');
            $path = (string) ($node['path'] ?? '');
            if ('' === $path || str_starts_with($name, '_') || str_starts_with($path, '/_')) {
                continue;
            }
            $methods = array_map('strtoupper', is_array($node['methods'] ?? null) ? $node['methods'] : []);
            $isMutating = false;
            foreach ($methods as $m) {
                if (isset(self::MUTATING_HTTP_METHODS[$m])) {
                    $isMutating = true;
                    break;
                }
            }
            if (!$isMutating) {
                continue;
            }
            // Check access_control_roles on route OR #[IsGranted] on handler method/class.
            $acRoles = is_array($node['access_control_roles'] ?? null) ? $node['access_control_roles'] : [];
            $protected = [] !== $acRoles && !in_array('PUBLIC_ACCESS', $acRoles, true);
            $handlerId = null;
            foreach ($outByNode[$id] ?? [] as $edge) {
                if ('handled_by' === ($edge['kind'] ?? null)) {
                    $handlerId = (string) $edge['to'];
                    break;
                }
            }
            if (!$protected && null !== $handlerId) {
                $protected = $this->hasPermissionEdge($handlerId, $outByNode);
                if (!$protected && str_contains($handlerId, '::')) {
                    $classId = explode('::', $handlerId, 2)[0];
                    $protected = $this->hasPermissionEdge($classId, $outByNode);
                }
            }
            // Check if explicitly placed on a `security: false` firewall.
            $disabledFirewall = false;
            foreach ($outByNode[$id] ?? [] as $edge) {
                if ('governed_by_firewall' === ($edge['kind'] ?? null)) {
                    $fw = $nodes[(string) $edge['to']] ?? [];
                    if (false === ($fw['security'] ?? true)) {
                        $disabledFirewall = true;
                    }
                }
            }
            if (!$protected && !$disabledFirewall && ($hasSecurityConfig || null !== $handlerId)) {
                $anomalies[] = [
                    'category' => 'unprotected_mutating_route',
                    'severity' => $hasSecurityConfig ? 'high' : 'medium',
                    'target' => $id,
                    'file' => $nodes[$handlerId]['file'] ?? $node['config_file'] ?? null,
                    'line' => $nodes[$handlerId]['start_line'] ?? null,
                    'title' => sprintf('Mutating route %s (%s %s) has no detected #[IsGranted] or access_control role.', $name, implode('|', $methods), $path),
                    'evidence' => ['methods' => $methods, 'path' => $path, 'handler' => $handlerId],
                    'recommended_action' => 'Add #[IsGranted] on the controller/method or an explicit security.yaml access_control entry (or confirm intentional public endpoint).',
                ];
            }
        }

        // A2. Stateful service mutation hazard (singleton DI services mutating properties outside __construct).
        $entityClasses = [];
        foreach ($nodes as $n) {
            if (($n['kind'] ?? null) === 'entity') {
                $entityClasses[(string) ($n['name'] ?? '')] = true;
            }
        }
        foreach ($nodes as $id => $node) {
            if (($node['kind'] ?? null) !== 'service' || true === ($node['alias'] ?? false)) {
                continue;
            }
            $cls = is_string($node['class'] ?? null) ? ltrim($node['class'], '\\') : null;
            if (null === $cls || isset($entityClasses[$cls])) {
                continue;
            }
            $sym = $nodes['symbol:'.$cls] ?? null;
            if (!is_array($sym) || !is_array($sym['mutated_properties'] ?? null) || [] === $sym['mutated_properties']) {
                continue;
            }
            // Skip services implementing ResetInterface (explicitly reset between requests).
            $implementsReset = false;
            foreach ($outByNode['symbol:'.$cls] ?? [] as $edge) {
                if ('implements' === ($edge['kind'] ?? null) && str_ends_with((string) $edge['to'], 'ResetInterface')) {
                    $implementsReset = true;
                    break;
                }
            }
            if ($implementsReset) {
                continue;
            }
            $propNames = array_keys($sym['mutated_properties']);
            $firstSite = $sym['mutated_properties'][$propNames[0]][0] ?? [];
            $anomalies[] = [
                'category' => 'stateful_service_mutation',
                'severity' => $workerMode ? 'high' : 'medium',
                'target' => $id,
                'file' => $sym['file'] ?? null,
                'line' => $firstSite['line'] ?? $sym['start_line'] ?? null,
                'title' => sprintf('Compiled singleton service %s mutates property %s outside __construct().', $cls, '$'.implode(', $', $propNames)),
                'evidence' => ['mutated_properties' => $sym['mutated_properties'], 'worker_mode_runtime' => $workerMode],
                'recommended_action' => 'Make the service stateless/readonly, move request state into method parameters, or implement Symfony\\Contracts\\Service\\ResetInterface.',
            ];
        }

        // A3. Unhandled Messenger messages & dead custom events.
        foreach ($nodes as $id => $node) {
            $kind = (string) ($node['kind'] ?? '');
            $name = (string) ($node['name'] ?? '');
            if ('message' === $kind) {
                $dispatched = $this->hasIncomingEdgeKind($id, 'dispatches_message', $inByNode);
                $handled = $this->hasIncomingEdgeKind($id, 'handles_message', $inByNode);
                if ($dispatched && !$handled) {
                    $anomalies[] = [
                        'category' => 'unhandled_message',
                        'severity' => 'high',
                        'target' => $id,
                        'file' => $this->firstEdgeFile($inByNode[$id] ?? [], 'dispatches_message'),
                        'line' => $this->firstEdgeLine($inByNode[$id] ?? [], 'dispatches_message'),
                        'title' => sprintf('Dispatched Messenger message %s has no registered handler.', $name),
                        'evidence' => ['dispatchers' => $this->edgeSources($inByNode[$id] ?? [], 'dispatches_message')],
                        'recommended_action' => 'Register an #[AsMessageHandler] for this message class or remove the stale dispatch.',
                    ];
                }
            } elseif ('event' === $kind) {
                if ($this->isBuiltinSymfonyEvent($name)) {
                    continue;
                }
                $dispatched = $this->hasIncomingEdgeKind($id, 'dispatches_event', $inByNode);
                $listened = $this->hasIncomingEdgeKind($id, 'listens_to', $inByNode);
                if ($dispatched && !$listened) {
                    $anomalies[] = [
                        'category' => 'dead_event',
                        'severity' => 'low',
                        'target' => $id,
                        'file' => $this->firstEdgeFile($inByNode[$id] ?? [], 'dispatches_event'),
                        'line' => $this->firstEdgeLine($inByNode[$id] ?? [], 'dispatches_event'),
                        'title' => sprintf('Custom event %s is dispatched but has zero registered listeners.', $name),
                        'evidence' => ['dispatchers' => $this->edgeSources($inByNode[$id] ?? [], 'dispatches_event')],
                        'recommended_action' => 'Confirm whether this is an intentional external hook point or dead event code.',
                    ];
                }
            }
        }

        // A4. Broken cross-layer references (missing routes, templates, components, stimulus, parameters).
        $routerCaptured = true === ($sources['router'] ?? false);
        $twigCaptured = true === ($sources['twig_ast'] ?? false);
        $stimulusCaptured = true === ($sources['stimulus'] ?? false);
        $yamlCaptured = true === ($sources['yaml_config'] ?? false);

        foreach ($nodes as $id => $node) {
            $kind = (string) ($node['kind'] ?? '');
            $name = (string) ($node['name'] ?? '');
            if ('route' === $kind && $routerCaptured && !isset($node['path']) && $this->hasIncomingEdgeKind($id, 'references_route', $inByNode)) {
                $anomalies[] = [
                    'category' => 'broken_reference',
                    'severity' => 'high',
                    'target' => $id,
                    'file' => $this->firstEdgeFile($inByNode[$id] ?? [], 'references_route'),
                    'line' => $this->firstEdgeLine($inByNode[$id] ?? [], 'references_route'),
                    'title' => sprintf('Referenced route "%s" is missing from the compiled Symfony router.', $name),
                    'evidence' => ['referrers' => $this->edgeSources($inByNode[$id] ?? [], 'references_route')],
                    'recommended_action' => 'Fix the route name or register the missing route definition.',
                ];
            } elseif ('template' === $kind && $twigCaptured && !isset($node['file']) && !str_starts_with($name, '@') && !str_contains($name, 'layout.html.twig')) {
                $refs = array_merge(
                    $this->edgeSources($inByNode[$id] ?? [], 'renders'),
                    $this->edgeSources($inByNode[$id] ?? [], 'extends'),
                    $this->edgeSources($inByNode[$id] ?? [], 'includes'),
                    $this->edgeSources($inByNode[$id] ?? [], 'embeds'),
                );
                if ([] !== $refs) {
                    $anomalies[] = [
                        'category' => 'broken_reference',
                        'severity' => 'high',
                        'target' => $id,
                        'file' => $this->firstEdgeFile($inByNode[$id] ?? []),
                        'line' => $this->firstEdgeLine($inByNode[$id] ?? []),
                        'title' => sprintf('Referenced Twig template "%s" does not exist in project template paths.', $name),
                        'evidence' => ['referrers' => array_values(array_unique($refs))],
                        'recommended_action' => 'Create the missing template or fix the template path.',
                    ];
                }
            } elseif ('component' === $kind && !isset($node['file']) && $this->hasIncomingEdgeKind($id, 'uses_component', $inByNode)) {
                $anomalies[] = [
                    'category' => 'broken_reference',
                    'severity' => 'medium',
                    'target' => $id,
                    'file' => $this->firstEdgeFile($inByNode[$id] ?? [], 'uses_component'),
                    'line' => $this->firstEdgeLine($inByNode[$id] ?? [], 'uses_component'),
                    'title' => sprintf('Twig component "%s" has no local class or conventional component template.', $name),
                    'evidence' => ['referrers' => $this->edgeSources($inByNode[$id] ?? [], 'uses_component')],
                    'recommended_action' => 'Check the component name, custom template directory or providing bundle.',
                ];
            } elseif ('stimulus' === $kind && $stimulusCaptured && true !== ($node['defined'] ?? false) && !str_contains($name, '--') && $this->hasIncomingEdgeKind($id, 'uses_stimulus', $inByNode)) {
                $anomalies[] = [
                    'category' => 'broken_reference',
                    'severity' => 'medium',
                    'target' => $id,
                    'file' => $this->firstEdgeFile($inByNode[$id] ?? [], 'uses_stimulus'),
                    'line' => $this->firstEdgeLine($inByNode[$id] ?? [], 'uses_stimulus'),
                    'title' => sprintf('Stimulus controller "%s" is referenced in Twig but not found in assets/controllers/.', $name),
                    'evidence' => ['referrers' => $this->edgeSources($inByNode[$id] ?? [], 'uses_stimulus')],
                    'recommended_action' => 'Add the controller file under assets/controllers/ or confirm it is provided by an external UX bundle.',
                ];
            } elseif ('parameter' === $kind && $yamlCaptured && !isset($node['config_file']) && !str_starts_with($name, 'kernel.') && !str_starts_with($name, 'env(') && $this->hasIncomingEdgeKind($id, 'uses_parameter', $inByNode)) {
                $anomalies[] = [
                    'category' => 'broken_reference',
                    'severity' => 'medium',
                    'target' => $id,
                    'file' => $this->firstEdgeFile($inByNode[$id] ?? [], 'uses_parameter'),
                    'line' => $this->firstEdgeLine($inByNode[$id] ?? [], 'uses_parameter'),
                    'title' => sprintf('Autowired parameter "%s" is not defined in project YAML configuration.', $name),
                    'evidence' => ['referrers' => $this->edgeSources($inByNode[$id] ?? [], 'uses_parameter')],
                    'recommended_action' => 'Define the parameter in config/services.yaml or verify it is registered by a bundle.',
                ];
            }
        }

        // A5. Orphan / dead surfaces (unreferenced templates on disk, unused FormTypes).
        foreach ($nodes as $id => $node) {
            $kind = (string) ($node['kind'] ?? '');
            if ('template' === $kind && isset($node['file'])) {
                $incoming = $inByNode[$id] ?? [];
                $file = (string) $node['file'];
                // Skip bundles/error/email/component anonymous templates that can be rendered implicitly.
                if ([] === $incoming && !str_contains($file, 'bundles/') && !str_contains($file, 'components/') && !str_contains($file, 'error')) {
                    $anomalies[] = [
                        'category' => 'orphan_surface',
                        'severity' => 'low',
                        'target' => $id,
                        'file' => $file,
                        'line' => 1,
                        'title' => sprintf('Twig template "%s" has no static callers, extensions, includes, or form themes.', (string) $node['name']),
                        'evidence' => ['file' => $file, 'dynamic_render_edges_exist' => $this->hasDynamicKind($dynamicEdges, 'renders')],
                        'recommended_action' => 'Remove dead template or check dynamic render expressions listed in dynamic_edges.',
                    ];
                }
            } elseif ('form' === $kind && isset($node['file']) && !$this->hasIncomingEdgeKind($id, 'uses_form', $inByNode)) {
                $anomalies[] = [
                    'category' => 'orphan_surface',
                    'severity' => 'low',
                    'target' => $id,
                    'file' => (string) $node['file'],
                    'line' => 1,
                    'title' => sprintf('FormType %s has no detected createForm() / FormFactory::create() callers.', (string) $node['name']),
                    'evidence' => ['file' => (string) $node['file']],
                    'recommended_action' => 'Confirm whether it is used as a nested sub-form field type or remove unused form class.',
                ];
            }
        }

        // A6. Untested high-blast-radius keystones (when tests/ exists in the project).
        $testsCaptured = true === ($sources['tests_ast'] ?? false);
        if ($testsCaptured) {
            $keystones = $this->rankKeystones($nodes, $outByNode, $inByNode, 10);
            foreach ($keystones as $ks) {
                if (!$ks['tested'] && $ks['blast_radius'] >= 3) {
                    $node = $nodes[$ks['id']] ?? [];
                    $anomalies[] = [
                        'category' => 'untested_keystone',
                        'severity' => $ks['blast_radius'] >= 6 ? 'high' : 'medium',
                        'target' => $ks['id'],
                        'file' => $node['file'] ?? $node['config_file'] ?? null,
                        'line' => $node['start_line'] ?? null,
                        'title' => sprintf('High-impact keystone %s (blast radius %d) has zero test references in tests/.', $ks['id'], $ks['blast_radius']),
                        'evidence' => ['blast_radius' => $ks['blast_radius'], 'layers_touched' => $ks['layers_touched']],
                        'recommended_action' => 'Add focused unit or functional tests covering this keystone before refactoring it.',
                    ];
                }
            }
        }

        // A7. Documentation reality drift (stale semantic IDs in Markdown code spans + broken links/anchors).
        $brokenLinks = $this->docsIndex->query($root, 'links', ['broken_only' => true]);
        foreach ((array) ($brokenLinks['links'] ?? []) as $bl) {
            if (!is_array($bl)) {
                continue;
            }
            $anomalies[] = [
                'category' => 'doc_drift',
                'severity' => 'medium',
                'target' => sprintf('doc:%s#%s', (string) ($bl['file'] ?? ''), (string) ($bl['section_slug'] ?? '')),
                'file' => $bl['file'] ?? null,
                'line' => $bl['line'] ?? null,
                'title' => sprintf('Broken Markdown link "%s" in %s: %s', (string) ($bl['target'] ?? ''), (string) ($bl['file'] ?? ''), (string) ($bl['reason'] ?? '')),
                'evidence' => $bl,
                'recommended_action' => 'Update or remove the broken Markdown link/anchor.',
            ];
        }
        foreach ($this->detectStaleDocNodeReferences($root, $nodes) as $staleRef) {
            $anomalies[] = [
                'category' => 'doc_drift',
                'severity' => 'medium',
                'target' => $staleRef['code_span'],
                'file' => $staleRef['file'],
                'line' => $staleRef['line'],
                'title' => sprintf('Doc %s#%s references `%s`, which does not exist in the compiled Symfony graph.', $staleRef['file'], $staleRef['slug'], $staleRef['code_span']),
                'evidence' => $staleRef,
                'recommended_action' => 'Update the documentation section with `symple docs replace-section` or restore the missing entity.',
            ];
        }

        // A8. Transitive dependency cycles (Tarjan SCC over DI injects/aliases, PHP calls, template extends/includes).
        foreach ($this->detectCycles($edges) as $cycle) {
            $firstNode = $nodes[$cycle[0]] ?? [];
            $anomalies[] = [
                'category' => 'dependency_cycle',
                'severity' => 'high',
                'target' => $cycle[0],
                'file' => $firstNode['file'] ?? null,
                'line' => $firstNode['start_line'] ?? null,
                'title' => sprintf('Circular dependency detected across %d nodes: %s', count($cycle), implode(' -> ', $cycle)),
                'evidence' => ['cycle' => $cycle],
                'recommended_action' => 'Break the cycle via an interface/event boundary or invert one dependency.',
            ];
        }

        // A9. Leaky controllers / God services (extreme DI fan-out).
        foreach ($nodes as $id => $node) {
            if (($node['kind'] ?? null) !== 'service' || true === ($node['alias'] ?? false)) {
                continue;
            }
            $injects = array_values(array_filter(
                $outByNode[$id] ?? [],
                static fn (array $e): bool => 'injects' === ($e['kind'] ?? null),
            ));
            if (count($injects) >= 8) {
                $cls = is_string($node['class'] ?? null) ? $node['class'] : (string) $node['name'];
                $sym = $nodes['symbol:'.$cls] ?? [];
                $anomalies[] = [
                    'category' => 'leaky_architecture',
                    'severity' => 'low',
                    'target' => $id,
                    'file' => $sym['file'] ?? $node['config_file'] ?? null,
                    'line' => $sym['start_line'] ?? null,
                    'title' => sprintf('High-fan-out service %s injects %d direct dependencies.', $cls, count($injects)),
                    'evidence' => ['dependency_count' => count($injects)],
                    'recommended_action' => 'Consider decomposing cohesive sub-responsibilities into focused collaborators.',
                ];
            }
        }

        // A10. CSP-hostile inline style="..." attributes in Twig templates.
        foreach ($nodes as $id => $node) {
            if (($node['kind'] ?? null) !== 'template') {
                continue;
            }
            $cspLines = is_array($node['csp_inline_styles'] ?? null) ? $node['csp_inline_styles'] : [];
            if ([] !== $cspLines) {
                $anomalies[] = [
                    'category' => 'csp_inline_style',
                    'severity' => 'low',
                    'target' => $id,
                    'file' => $node['file'] ?? null,
                    'line' => $cspLines[0],
                    'title' => sprintf('Template "%s" contains %d inline style attribute(s) that fail under strict CSP.', (string) $node['name'], count($cspLines)),
                    'evidence' => ['lines' => $cspLines],
                    'recommended_action' => 'Replace inline style attributes with CSS classes, CSS custom properties, or SVG geometry.',
                ];
            }
        }

        // A11. Undeclared `%env(NAME)%` references missing from `.env` template (keys only, zero secret values!).
        if (is_file($root.'/.env')) {
            foreach ($nodes as $id => $node) {
                if (($node['kind'] ?? null) !== 'env_var') {
                    continue;
                }
                if (false === ($node['declared_in_env'] ?? true)) {
                    $anomalies[] = [
                        'category' => 'env_var_undeclared',
                        'severity' => 'medium',
                        'target' => $id,
                        'file' => $this->firstEdgeFile($inByNode[$id] ?? [], 'uses_env_var'),
                        'line' => $this->firstEdgeLine($inByNode[$id] ?? [], 'uses_env_var'),
                        'title' => sprintf('Environment variable "%s" is referenced in config/PHP but not declared in .env.', (string) $node['name']),
                        'evidence' => ['referrers' => $this->edgeSources($inByNode[$id] ?? [], 'uses_env_var')],
                        'recommended_action' => 'Declare a non-secret placeholder default in .env so new environments and CI boot reliably.',
                    ];
                }
            }
        }

        // A12. Static opacity hotspots (unparseable files).
        foreach ($incompleteFiles as $inc) {
            if (!is_array($inc)) {
                continue;
            }
            $anomalies[] = [
                'category' => 'parse_incomplete',
                'severity' => 'medium',
                'target' => 'file:'.(string) ($inc['file'] ?? ''),
                'file' => $inc['file'] ?? null,
                'line' => 1,
                'title' => sprintf('Unparseable %s file "%s": %s', (string) ($inc['kind'] ?? 'source'), (string) ($inc['file'] ?? ''), (string) ($inc['reason'] ?? '')),
                'evidence' => $inc,
                'recommended_action' => 'Fix syntax or register custom tag handling so static graph analysis is complete.',
            ];
        }

        // Custom domain-boundary invariant violations (if `.symple/mago/invariants.json` defines `domain_boundaries`).
        $invariants = $this->loadInvariants($root, $stateDir);
        if ([] !== ($invariants['domain_boundaries'] ?? [])) {
            $domainInfo = $this->computeDomains($nodes, $edges);
            foreach ($domainInfo['cross_domain_edges'] as $cde) {
                $fromDom = $cde['from_domain'];
                $toDom = $cde['to_domain'];
                $forbidden = $invariants['domain_boundaries'][$fromDom]['forbid'] ?? [];
                if (is_array($forbidden) && in_array($toDom, $forbidden, true)) {
                    $anomalies[] = [
                        'category' => 'domain_boundary_violation',
                        'severity' => 'high',
                        'target' => $cde['from'],
                        'file' => $cde['meta']['file'] ?? ($nodes[$cde['from']]['file'] ?? null),
                        'line' => $cde['meta']['line'] ?? null,
                        'title' => sprintf('Domain boundary violation: %s (%s) --%s--> %s (%s).', $cde['from'], $fromDom, $cde['kind'], $cde['to'], $toDom),
                        'evidence' => $cde,
                        'recommended_action' => sprintf('Remove direct dependency from domain %s into forbidden domain %s.', $fromDom, $toDom),
                    ];
                }
            }
        }

        // Filter out explicitly accepted exceptions from invariants.json.
        $accepted = array_fill_keys(
            array_map('strval', (array) ($invariants['accepted_exceptions'] ?? [])),
            true,
        );
        if ([] !== $accepted) {
            $anomalies = array_values(array_filter(
                $anomalies,
                static fn (array $a): bool => !isset($accepted[$a['category'].':'.$a['target']]),
            ));
        }

        $sevRank = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($anomalies, static fn (array $a, array $b): int => [
            $sevRank[$a['severity']] ?? 9,
            $a['category'],
            $a['target'],
        ] <=> [
            $sevRank[$b['severity']] ?? 9,
            $b['category'],
            $b['target'],
        ]);

        return $anomalies;
    }

    /**
     * @param array<string, mixed> $graph
     * @param array<string, mixed> $ecosystem
     *
     * @return array<string, mixed>
     */
    private function briefing(string $root, string $stateDir, array $graph, string $generation, array $ecosystem): array
    {
        /** @var array<string, array<string, mixed>> $nodes */
        $nodes = $graph['nodes'];
        /** @var list<array<string, mixed>> $edges */
        $edges = $graph['edges'];
        [$outByNode, $inByNode] = $this->buildAdjacency($edges);

        $countsByKind = [];
        $entrypoints = ['routes' => 0, 'commands' => 0, 'messages' => 0, 'event_listeners' => 0];
        foreach ($nodes as $id => $node) {
            $k = (string) ($node['kind'] ?? 'unknown');
            $countsByKind[$k] = ($countsByKind[$k] ?? 0) + 1;
            if ('route' === $k && isset($node['path'])) {
                ++$entrypoints['routes'];
            } elseif ('command' === $k) {
                ++$entrypoints['commands'];
            } elseif ('message' === $k) {
                ++$entrypoints['messages'];
            }
        }
        foreach ($edges as $edge) {
            if ('listens_to' === ($edge['kind'] ?? null)) {
                ++$entrypoints['event_listeners'];
            }
        }
        ksort($countsByKind, SORT_STRING);

        $domains = $this->computeDomains($nodes, $edges);
        $keystones = $this->rankKeystones($nodes, $outByNode, $inByNode, 10);
        $anomalies = $this->detectAnomalies($root, $stateDir, $graph, $ecosystem);
        $sevCounts = ['high' => 0, 'medium' => 0, 'low' => 0];
        $catCounts = [];
        foreach ($anomalies as $a) {
            $sev = (string) $a['severity'];
            if (isset($sevCounts[$sev])) {
                ++$sevCounts[$sev];
            }
            $cat = (string) $a['category'];
            $catCounts[$cat] = ($catCounts[$cat] ?? 0) + 1;
        }
        ksort($catCounts, SORT_STRING);

        $runtimeHotspots = $this->readRuntimeHotspots($root);
        $evolution = $this->evolutionLedger->history($root, $stateDir, 5);
        $docs = $this->docsIndex->query($root, 'list');

        return [
            'status' => 'completed',
            'summary' => sprintf(
                'Briefing: %d nodes (%d domains, %d keystones), %d anomalies (%d high, %d medium, %d low), %d Markdown docs.',
                count($nodes),
                count($domains['domains']),
                count($keystones),
                count($anomalies),
                $sevCounts['high'],
                $sevCounts['medium'],
                $sevCounts['low'],
                (int) ($docs['total'] ?? 0),
            ),
            'action' => 'briefing',
            'complete' => true,
            'preparation_generation' => $generation,
            'ecosystem' => $ecosystem,
            'topology' => [
                'total_nodes' => count($nodes),
                'total_edges' => count($edges),
                'counts_by_kind' => [] === $countsByKind ? new \stdClass() : $countsByKind,
                'entrypoints' => $entrypoints,
                'docs_count' => (int) ($docs['total'] ?? 0),
                'sources' => $graph['sources'] ?? [],
            ],
            'domains' => $domains['domains'],
            'cross_domain_edges_count' => count($domains['cross_domain_edges']),
            'keystones' => $keystones,
            'anomalies_summary' => [
                'total' => count($anomalies),
                'by_severity' => $sevCounts,
                'by_category' => [] === $catCounts ? new \stdClass() : $catCounts,
                'top_findings' => array_slice($anomalies, 0, 15),
            ],
            'runtime_hotspots' => $runtimeHotspots,
            'evolution' => [
                'total_snapshots' => $evolution['total_snapshots'],
                'latest_delta' => $evolution['latest_delta'],
                'trajectory' => $evolution['trajectory'],
            ],
            'honesty' => [
                'graph_complete' => true === ($graph['graph_complete'] ?? true),
                'incomplete_files_count' => is_array($graph['incomplete_files'] ?? null) ? count($graph['incomplete_files']) : 0,
                'dynamic_edges_count' => is_array($graph['dynamic_edges'] ?? null) ? count($graph['dynamic_edges']) : 0,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $graph
     * @param array<string, mixed> $ecosystem
     *
     * @return array<string, mixed>
     */
    private function anomaliesResult(
        string $root,
        string $stateDir,
        array $graph,
        string $generation,
        array $ecosystem,
        string $severityFilter,
        string $categoryFilter,
        int $limit,
    ): array {
        if ('' !== $severityFilter && !in_array($severityFilter, ['high', 'medium', 'low'], true)) {
            throw new \InvalidArgumentException('Severity filter must be high, medium, or low.');
        }
        $all = $this->detectAnomalies($root, $stateDir, $graph, $ecosystem);
        $filtered = array_values(array_filter($all, static function (array $item) use ($severityFilter, $categoryFilter): bool {
            if ('' !== $severityFilter && $item['severity'] !== $severityFilter) {
                return false;
            }
            if ('' !== $categoryFilter && $item['category'] !== $categoryFilter) {
                return false;
            }

            return true;
        }));
        $total = count($filtered);
        $sliced = array_slice($filtered, 0, $limit);

        return [
            'status' => 'completed',
            'summary' => sprintf('Detected %d cross-plane anomaly finding(s) (showing %d).', $total, count($sliced)),
            'action' => 'anomalies',
            'complete' => true,
            'preparation_generation' => $generation,
            'severity_filter' => '' === $severityFilter ? null : $severityFilter,
            'category_filter' => '' === $categoryFilter ? null : $categoryFilter,
            'total' => $total,
            'truncated' => $total > count($sliced),
            'anomalies' => $sliced,
            'dynamic_edges_count' => is_array($graph['dynamic_edges'] ?? null) ? count($graph['dynamic_edges']) : 0,
            'graph_complete' => true === ($graph['graph_complete'] ?? true),
        ];
    }

    /**
     * @param array<string, mixed> $graph
     *
     * @return array<string, mixed>
     */
    private function domainsResult(array $graph, string $generation): array
    {
        $domains = $this->computeDomains($graph['nodes'], $graph['edges']);

        return [
            'status' => 'completed',
            'summary' => sprintf('Inferred %d domain cluster(s) with %d cross-domain edge(s).', count($domains['domains']), count($domains['cross_domain_edges'])),
            'action' => 'domains',
            'complete' => true,
            'preparation_generation' => $generation,
            'domains' => $domains['domains'],
            'cross_domain_edges' => array_slice($domains['cross_domain_edges'], 0, 100),
        ];
    }

    /**
     * @param array<string, mixed> $graph
     *
     * @return array<string, mixed>
     */
    private function traceResult(string $root, array $graph, string $generation, string $query, int $maxDepth): array
    {
        if ('' === $query) {
            throw new \InvalidArgumentException('Intelligence trace requires a non-empty semantic node ID or name.');
        }
        $nodes = $graph['nodes'];
        $edges = $graph['edges'];
        [$rootId, $relatedIds] = $this->resolveTraceCandidates($nodes, $query);
        if (null === $rootId) {
            return [
                'status' => 'completed',
                'summary' => sprintf("No graph node matches '%s'.", $query),
                'action' => 'trace',
                'query' => $query,
                'found' => false,
                'ambiguous' => false,
                'candidates' => [],
                'related' => [],
                'complete' => true,
                'preparation_generation' => $generation,
                'root' => null,
                'layers' => new \stdClass(),
                'edges' => [],
                'doc_references' => [],
                'dynamic_edges' => [],
            ];
        }

        [$outByNode, $inByNode] = $this->buildAdjacency($edges);
        $visited = [$rootId => 0];
        $queue = [[$rootId, 0]];
        $tracedEdges = [];

        while ([] !== $queue) {
            [$cur, $dist] = array_shift($queue);
            if ($dist >= $maxDepth) {
                continue;
            }
            // Follow outgoing execution edges + incoming test/config/security governance edges!
            foreach ($outByNode[$cur] ?? [] as $edge) {
                $next = (string) $edge['to'];
                $sig = json_encode($edge, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $tracedEdges[$sig] = $edge;
                if (!isset($visited[$next]) && count($visited) < 200) {
                    $visited[$next] = $dist + 1;
                    $queue[] = [$next, $dist + 1];
                }
            }
            foreach ($inByNode[$cur] ?? [] as $edge) {
                $ek = (string) ($edge['kind'] ?? '');
                if (in_array($ek, ['tests_target', 'configures', 'governs_entity', 'handles_message', 'listens_to'], true)) {
                    $src = (string) $edge['from'];
                    $sig = json_encode($edge, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    $tracedEdges[$sig] = $edge;
                    if (!isset($visited[$src]) && count($visited) < 200) {
                        $visited[$src] = $dist + 1;
                    }
                }
            }
        }

        $layers = [];
        foreach (array_keys($visited) as $id) {
            if (!isset($nodes[$id])) {
                continue;
            }
            $k = (string) ($nodes[$id]['kind'] ?? 'other');
            $layers[$k][] = $nodes[$id];
        }
        ksort($layers, SORT_STRING);

        $docRefs = $this->docsIndex->referencesForTargets($root, array_keys($visited), 30);
        $dynEdges = array_values(array_filter(
            (array) ($graph['dynamic_edges'] ?? []),
            static fn (array $d): bool => isset($visited[(string) ($d['from'] ?? '')]),
        ));

        $allCandidates = [$rootId, ...$relatedIds];

        return [
            'status' => 'completed',
            'summary' => sprintf("Traced '%s' across %d operational layer(s) (%d node(s), %d doc ref(s)).", $rootId, count($layers), count($visited), count($docRefs)),
            'action' => 'trace',
            'query' => $query,
            'found' => true,
            'ambiguous' => count($allCandidates) > 1,
            'candidates' => $allCandidates,
            'related' => $relatedIds,
            'complete' => true,
            'preparation_generation' => $generation,
            'root' => $nodes[$rootId],
            'layers' => [] === $layers ? new \stdClass() : $layers,
            'edges' => array_values($tracedEdges),
            'doc_references' => $docRefs,
            'dynamic_edges' => $dynEdges,
        ];
    }

    /**
     * Pre-flight change impact simulator accepting semantic node IDs AND/OR relative file paths!
     *
     * @param array<string, mixed> $graph
     * @param array<string, mixed> $ecosystem
     * @param list<string>         $targets
     *
     * @return array<string, mixed>
     */
    private function simulateResult(
        string $root,
        string $stateDir,
        array $graph,
        string $generation,
        array $ecosystem,
        array $targets,
        int $depth,
    ): array {
        if ([] === $targets) {
            throw new \InvalidArgumentException('Intelligence simulate requires one or more semantic node IDs or project-relative file paths.');
        }
        $nodes = $graph['nodes'];
        $edges = $graph['edges'];
        [$outByNode, $inByNode] = $this->buildAdjacency($edges);

        $seedIds = [];
        $unresolved = [];
        foreach ($targets as $target) {
            $norm = ltrim(trim($target), './');
            $matchedFile = false;
            foreach ($nodes as $id => $node) {
                if (($node['file'] ?? null) === $norm || ($node['config_file'] ?? null) === $norm) {
                    $seedIds[$id] = true;
                    $matchedFile = true;
                }
            }
            if ($matchedFile) {
                continue;
            }
            $resolved = $this->resolveNodeId($nodes, $target);
            if (null !== $resolved) {
                $seedIds[$resolved] = true;
            } else {
                $unresolved[] = $target;
            }
        }

        // BFS incoming blast radius from all seeds (plus 1-hop outgoing security/firewall governance).
        $visited = [];
        $queue = [];
        foreach (array_keys($seedIds) as $sid) {
            $visited[$sid] = 0;
            $queue[] = [$sid, 0];
        }
        while ([] !== $queue) {
            [$cur, $dist] = array_shift($queue);
            if ($dist >= $depth) {
                continue;
            }
            foreach ($inByNode[$cur] ?? [] as $edge) {
                $src = (string) $edge['from'];
                if (!isset($visited[$src]) && count($visited) < 300) {
                    $visited[$src] = $dist + 1;
                    $queue[] = [$src, $dist + 1];
                }
            }
        }

        $impactedByLayer = [];
        $requiredTests = [];
        $securityImpact = [];
        $untestedNodes = [];

        foreach (array_keys($visited) as $id) {
            $node = $nodes[$id] ?? null;
            if (!is_array($node)) {
                continue;
            }
            $kind = (string) ($node['kind'] ?? 'other');
            if ('test' === $kind) {
                $requiredTests[$id] = [
                    'test' => $node['name'] ?? $id,
                    'file' => $node['file'] ?? null,
                    'methods_count' => is_array($node['test_methods'] ?? null) ? count($node['test_methods']) : 0,
                ];
                continue;
            }
            $impactedByLayer[$kind][] = $id;
            if ('permission' === $kind || 'firewall' === $kind) {
                $securityImpact[$id] = $node;
            }
            foreach ($outByNode[$id] ?? [] as $oe) {
                if (in_array($oe['kind'] ?? '', ['requires_permission', 'governed_by_firewall'], true)) {
                    $secId = (string) $oe['to'];
                    if (isset($nodes[$secId])) {
                        $securityImpact[$secId] = $nodes[$secId];
                    }
                }
            }
            if (in_array($kind, ['route', 'service', 'command', 'message', 'entity'], true)
                && !$this->hasIncomingEdgeKind($id, 'tests_target', $inByNode)) {
                $untestedNodes[] = $id;
            }
        }
        ksort($impactedByLayer, SORT_STRING);
        ksort($requiredTests, SORT_STRING);
        sort($untestedNodes, SORT_STRING);

        $docRefs = $this->docsIndex->referencesForTargets($root, array_keys($visited), 30);
        $dynWarnings = array_values(array_filter(
            (array) ($graph['dynamic_edges'] ?? []),
            static fn (array $d): bool => isset($visited[(string) ($d['from'] ?? '')]),
        ));

        $impactCount = count($visited) - count($requiredTests);
        $complete = [] === $unresolved;
        $risk = match (true) {
            [] !== $securityImpact || $impactCount >= 20 => 'critical',
            $impactCount >= 10 || ([] !== $untestedNodes && count($untestedNodes) >= 3) || [] !== $dynWarnings => 'high',
            $impactCount >= 4 || [] !== $docRefs => 'medium',
            // Keep elevated risks from resolved seeds, but never infer low risk from partial coverage.
            !$complete => 'unknown',
            default => 'low',
        };

        $summary = sprintf(
            'Simulated change to %d seed node(s): %s risk, %d impacted node(s), %d test file(s) to run, %d doc section(s) affected.',
            count($seedIds),
            strtoupper($risk),
            $impactCount,
            count($requiredTests),
            count($docRefs),
        );
        if ([] === $seedIds) {
            $summary = 'All simulation targets are unresolved in the prepared graph. Risk is unknown.';
        } elseif (!$complete) {
            $summary = sprintf('%d unresolved target(s). Impact covers only resolved targets. ', count($unresolved)).$summary;
        }

        return [
            'status' => $complete ? 'completed' : 'incomplete',
            'summary' => $summary,
            'action' => 'simulate',
            'complete' => $complete,
            'preparation_generation' => $generation,
            'risk_level' => $risk,
            'seed_nodes' => array_keys($seedIds),
            'unresolved_targets' => $unresolved,
            'impacted_count' => $impactCount,
            'impacted_by_layer' => [] === $impactedByLayer ? new \stdClass() : $impactedByLayer,
            'required_tests' => array_values($requiredTests),
            'untested_impacted_nodes' => $untestedNodes,
            'security_impact' => array_values($securityImpact),
            'affected_docs' => $docRefs,
            'dynamic_warnings' => $dynWarnings,
            'ecosystem_advisories' => $ecosystem['advisories'] ?? [],
        ];
    }

    /**
     * @param array<string, mixed> $graph
     * @param array<string, mixed> $ecosystem
     *
     * @return array<string, mixed>
     */
    private function invariantsResult(string $root, string $stateDir, array $graph, string $generation, array $ecosystem, bool $checkMode): array
    {
        $paths = PreparationSnapshot::pathsFor($stateDir);
        $invariants = $this->loadInvariants($root, $stateDir);
        $anomalies = $this->detectAnomalies($root, $stateDir, $graph, $ecosystem);

        $forbidCategories = array_fill_keys(array_map('strval', (array) ($invariants['forbid_anomalies'] ?? [])), true);
        $forbidSeverities = array_fill_keys(array_map('strval', (array) ($invariants['forbid_severities'] ?? [])), true);

        $violations = [];
        foreach ($anomalies as $a) {
            if ('domain_boundary_violation' === $a['category']
                || isset($forbidCategories[$a['category']])
                || isset($forbidSeverities[$a['severity']])) {
                $violations[] = $a;
            }
        }

        $failed = $checkMode && [] !== $violations;

        return [
            'status' => $failed ? 'incomplete' : 'completed',
            'summary' => $failed
                ? sprintf('Architectural invariant check failed with %d violation(s).', count($violations))
                : sprintf('Evaluated architectural invariants (%s): %d violation(s).', $paths['invariants'], count($violations)),
            'action' => 'invariants',
            'complete' => !$failed,
            'preparation_generation' => $generation,
            'invariants_file' => $paths['invariants'],
            'configured' => $invariants['configured'],
            'rules' => [
                'forbid_anomalies' => $invariants['forbid_anomalies'],
                'forbid_severities' => $invariants['forbid_severities'],
                'domain_boundaries' => [] === $invariants['domain_boundaries'] ? new \stdClass() : $invariants['domain_boundaries'],
                'accepted_exceptions' => $invariants['accepted_exceptions'],
            ],
            'violations_count' => count($violations),
            'violations' => $violations,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param list<array<string, mixed>>          $edges
     *
     * @return array{domains: list<array<string, mixed>>, cross_domain_edges: list<array<string, mixed>>}
     */
    private function computeDomains(array $nodes, array $edges): array
    {
        $nodeDomain = [];
        $domainMembers = [];

        foreach ($nodes as $id => $node) {
            $kind = (string) ($node['kind'] ?? '');
            if (!in_array($kind, ['symbol', 'service', 'entity', 'form', 'message', 'component'], true)) {
                continue;
            }
            $name = ltrim((string) ($node['name'] ?? ''), '\\');
            $cls = str_contains($name, '::') ? explode('::', $name, 2)[0] : $name;
            if (!str_starts_with($cls, 'App\\') && !isset($node['file'])) {
                continue;
            }
            $domain = $this->inferDomainName($cls);
            $nodeDomain[$id] = $domain;
            $domainMembers[$domain][] = $id;
        }

        $internalCounts = [];
        $crossEdges = [];
        foreach ($edges as $edge) {
            $from = (string) ($edge['from'] ?? '');
            $to = (string) ($edge['to'] ?? '');
            if (!isset($nodeDomain[$from], $nodeDomain[$to])) {
                continue;
            }
            $dFrom = $nodeDomain[$from];
            $dTo = $nodeDomain[$to];
            if ($dFrom === $dTo) {
                $internalCounts[$dFrom] = ($internalCounts[$dFrom] ?? 0) + 1;
            } else {
                $crossEdges[] = [
                    'from' => $from,
                    'from_domain' => $dFrom,
                    'to' => $to,
                    'to_domain' => $dTo,
                    'kind' => (string) ($edge['kind'] ?? ''),
                    'meta' => $edge['meta'] ?? [],
                ];
            }
        }

        $domains = [];
        ksort($domainMembers, SORT_STRING);
        foreach ($domainMembers as $domName => $members) {
            sort($members, SORT_STRING);
            $internal = $internalCounts[$domName] ?? 0;
            $external = 0;
            foreach ($crossEdges as $ce) {
                if ($ce['from_domain'] === $domName || $ce['to_domain'] === $domName) {
                    ++$external;
                }
            }
            $cohesion = ($internal + $external) > 0 ? round($internal / ($internal + $external), 2) : 1.0;
            $domains[] = [
                'name' => $domName,
                'node_count' => count($members),
                'internal_edges' => $internal,
                'cross_domain_edges' => $external,
                'cohesion' => $cohesion,
                'sample_nodes' => array_slice($members, 0, 10),
            ];
        }

        return ['domains' => $domains, 'cross_domain_edges' => $crossEdges];
    }

    private function inferDomainName(string $fqcn): string
    {
        $parts = explode('\\', ltrim($fqcn, '\\'));
        // Standard Symfony structure: App\<Layer>\<Domain>\... or App\<Domain>\...
        $layers = ['Controller', 'Service', 'Entity', 'Repository', 'Form', 'Message', 'MessageHandler', 'Event', 'EventListener', 'EventSubscriber', 'Command', 'Security', 'Twig', 'Dto', 'DTO', 'Infrastructure', 'Application', 'Domain'];
        if (count($parts) >= 3 && 'App' === $parts[0]) {
            if (in_array($parts[1], $layers, true)) {
                return count($parts) >= 4 ? $parts[2] : $parts[1];
            }

            return $parts[1];
        }

        return $parts[1] ?? $parts[0];
    }

    /**
     * Rank top load-bearing keystone nodes by multi-hop blast radius, degree, and layer span.
     *
     * @param array<string, array<string, mixed>>      $nodes
     * @param array<string, list<array<string, mixed>>> $outByNode
     * @param array<string, list<array<string, mixed>>> $inByNode
     *
     * @return list<array<string, mixed>>
     */
    private function rankKeystones(array $nodes, array $outByNode, array $inByNode, int $topN): array
    {
        $scored = [];
        foreach ($nodes as $id => $node) {
            $kind = (string) ($node['kind'] ?? '');
            if (in_array($kind, ['attribute', 'test', 'config'], true)) {
                continue;
            }
            $inEdges = $inByNode[$id] ?? [];
            $outEdges = $outByNode[$id] ?? [];
            if ([] === $inEdges && [] === $outEdges) {
                continue;
            }
            // Compute 3-hop incoming blast radius.
            $visited = [$id => 0];
            $queue = [[$id, 0]];
            $layers = [$kind => true];
            $tests = [];
            while ([] !== $queue) {
                [$cur, $dist] = array_shift($queue);
                foreach ($inByNode[$cur] ?? [] as $e) {
                    $src = (string) $e['from'];
                    if ('tests_target' === ($e['kind'] ?? null)) {
                        $tests[$src] = $nodes[$src]['file'] ?? $src;
                        continue;
                    }
                    if ($dist < 3 && !isset($visited[$src]) && count($visited) < 100) {
                        $visited[$src] = $dist + 1;
                        $queue[] = [$src, $dist + 1];
                        if (isset($nodes[$src]['kind'])) {
                            $layers[(string) $nodes[$src]['kind']] = true;
                        }
                    }
                }
            }
            $blast = count($visited) - 1;
            $score = ($blast * 3) + count($inEdges) + count($outEdges) + (count($layers) * 2);
            if ($score <= 0) {
                continue;
            }
            $scored[] = [
                'id' => $id,
                'kind' => $kind,
                'name' => (string) ($node['name'] ?? $id),
                'score' => $score,
                'blast_radius' => $blast,
                'in_degree' => count($inEdges),
                'out_degree' => count($outEdges),
                'layers_touched' => count($layers),
                'tested' => [] !== $tests,
                'test_files' => array_values(array_unique($tests)),
            ];
        }

        usort($scored, static fn (array $a, array $b): int => [
            -$a['score'],
            -$a['blast_radius'],
            $a['id'],
        ] <=> [
            -$b['score'],
            -$b['blast_radius'],
            $b['id'],
        ]);

        return array_slice($scored, 0, $topN);
    }

    /**
     * Tarjan's Strongly Connected Components over dependency/call/template edges.
     *
     * @param list<array<string, mixed>> $edges
     *
     * @return list<list<string>>
     */
    private function detectCycles(array $edges): array
    {
        $cycleEdgeKinds = ['injects' => true, 'aliases' => true, 'calls' => true, 'extends' => true, 'includes' => true];
        $adj = [];
        $allNodes = [];
        foreach ($edges as $edge) {
            if (!isset($cycleEdgeKinds[(string) ($edge['kind'] ?? '')])) {
                continue;
            }
            $from = (string) ($edge['from'] ?? '');
            $to = (string) ($edge['to'] ?? '');
            if ('' === $from || '' === $to) {
                continue;
            }
            $adj[$from][] = $to;
            $allNodes[$from] = true;
            $allNodes[$to] = true;
        }

        $index = 0;
        $indices = [];
        $lowlink = [];
        $onStack = [];
        $stack = [];
        $cycles = [];

        $strongConnect = static function (string $v) use (&$strongConnect, &$index, &$indices, &$lowlink, &$onStack, &$stack, &$cycles, $adj): void {
            $indices[$v] = $index;
            $lowlink[$v] = $index;
            ++$index;
            $stack[] = $v;
            $onStack[$v] = true;

            foreach ($adj[$v] ?? [] as $w) {
                if (!isset($indices[$w])) {
                    $strongConnect($w);
                    $lowlink[$v] = min($lowlink[$v], $lowlink[$w]);
                } elseif ($onStack[$w] ?? false) {
                    $lowlink[$v] = min($lowlink[$v], $indices[$w]);
                }
            }

            if ($lowlink[$v] === $indices[$v]) {
                $scc = [];
                do {
                    $w = array_pop($stack);
                    $onStack[$w] = false;
                    $scc[] = $w;
                } while ($w !== $v);
                if (count($scc) > 1) {
                    sort($scc, SORT_STRING);
                    $cycles[] = $scc;
                } elseif (in_array($v, $adj[$v] ?? [], true)) {
                    $cycles[] = [$v, $v];
                }
            }
        };

        foreach (array_keys($allNodes) as $v) {
            if (!isset($indices[$v])) {
                $strongConnect($v);
            }
        }

        usort($cycles, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $cycles;
    }

    /**
     * Detect Markdown code spans explicitly using semantic node IDs (`route:...`, `service:...`,
     * `template:...`, `entity:...`, `command:...`, `message:...`, `event:...`) that no longer
     * exist in the compiled Symfony graph!
     *
     * @param array<string, array<string, mixed>> $nodes
     *
     * @return list<array<string, mixed>>
     */
    private function detectStaleDocNodeReferences(string $root, array $nodes): array
    {
        $checkedPrefixes = ['route:', 'service:', 'template:', 'entity:', 'command:', 'message:', 'workflow:', 'firewall:'];
        $listed = $this->docsIndex->query($root, 'list');
        $stale = [];

        foreach ((array) ($listed['documents'] ?? []) as $doc) {
            $rel = (string) ($doc['path'] ?? '');
            if ('' === $rel) {
                continue;
            }
            $parsed = $this->docsIndex->parseFile($root, $rel);
            if (null === $parsed) {
                continue;
            }
            foreach ($parsed['sections'] as $section) {
                foreach ($section['code_spans'] as $span) {
                    $matchedPrefix = false;
                    foreach ($checkedPrefixes as $prefix) {
                        if (str_starts_with($span, $prefix) && strlen($span) > strlen($prefix) && !str_contains($span, ' ') && !str_contains($span, '<') && !str_contains($span, '...')) {
                            $matchedPrefix = true;
                            break;
                        }
                    }
                    if (!$matchedPrefix) {
                        continue;
                    }
                    if (!isset($nodes[$span])) {
                        $stale[] = [
                            'file' => $rel,
                            'slug' => $section['slug'],
                            'line' => $section['start_line'],
                            'code_span' => $span,
                        ];
                    }
                }
            }
        }

        return $stale;
    }

    /** @return list<array<string, mixed>> */
    private function readRuntimeHotspots(string $root): array
    {
        try {
            $report = $this->browserDiagnostics->read($root, '');
            $hotspots = [];
            foreach ((array) ($report['responses'] ?? []) as $resp) {
                if (!is_array($resp)) {
                    continue;
                }
                if ((int) ($resp['status'] ?? 200) >= 400) {
                    $hotspots[] = [
                        'status' => $resp['status'],
                        'method' => $resp['method'] ?? 'GET',
                        'url' => $resp['url'] ?? '',
                        'profile_uri' => $resp['profileUri'] ?? null,
                        'semantic_node' => $resp['semanticNode'] ?? null,
                        'handler_symbol' => $resp['handlerSymbol'] ?? null,
                    ];
                }
            }

            return $hotspots;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array{configured: bool, forbid_anomalies: list<string>, forbid_severities: list<string>, domain_boundaries: array<string, mixed>, accepted_exceptions: list<string>} */
    private function loadInvariants(string $root, string $stateDir): array
    {
        $paths = PreparationSnapshot::pathsFor($stateDir);
        $file = $root.'/'.$paths['invariants'];
        $empty = [
            'configured' => false,
            'forbid_anomalies' => [],
            'forbid_severities' => [],
            'domain_boundaries' => [],
            'accepted_exceptions' => [],
        ];
        if (is_link($file) || !is_file($file) || !is_readable($file) || (int) filesize($file) > 512 * 1024) {
            return $empty;
        }
        try {
            $data = json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return $empty;
        }
        if (!is_array($data)) {
            return $empty;
        }

        return [
            'configured' => true,
            'forbid_anomalies' => array_values(array_filter(array_map('strval', (array) ($data['forbid_anomalies'] ?? [])))),
            'forbid_severities' => array_values(array_filter(array_map('strval', (array) ($data['forbid_severities'] ?? [])))),
            'domain_boundaries' => is_array($data['domain_boundaries'] ?? null) ? $data['domain_boundaries'] : [],
            'accepted_exceptions' => array_values(array_filter(array_map('strval', (array) ($data['accepted_exceptions'] ?? [])))),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: string}|null */
    private function loadFreshGraph(string $root, string $graphRelative): ?array
    {
        $before = $this->snapshot->readiness($root);
        if (!$before['enabled'] || !$before['fresh'] || !is_string($before['generation'] ?? null)) {
            return null;
        }
        $generation = $before['generation'];
        try {
            $raw = $this->snapshot->readFile($root, $graphRelative, PreparationSnapshot::MAX_OUTPUT_BYTES);
            $data = json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($data) || '1' !== ($data['schema_version'] ?? null) || !is_array($data['nodes'] ?? null) || !is_array($data['edges'] ?? null)) {
            return null;
        }
        $after = $this->snapshot->readiness($root);
        if (!$after['enabled'] || !$after['fresh'] || ($after['generation'] ?? null) !== $generation) {
            return null;
        }

        return [$data, $generation];
    }

    /**
     * @param list<array<string, mixed>> $edges
     *
     * @return array{0: array<string, list<array<string, mixed>>>, 1: array<string, list<array<string, mixed>>>}
     */
    private function buildAdjacency(array $edges): array
    {
        $out = [];
        $in = [];
        foreach ($edges as $edge) {
            $from = (string) ($edge['from'] ?? '');
            $to = (string) ($edge['to'] ?? '');
            if ('' !== $from && '' !== $to) {
                $out[$from][] = $edge;
                $in[$to][] = $edge;
            }
        }

        return [$out, $in];
    }

    /**
     * Pure trace resolution boundary returning `[?primaryId, relatedIds]` ordered
     * identically to SymfonyGraph::KIND_PRIORITY.
     *
     * @param array<string, array<string, mixed>> $nodes
     *
     * @return array{0: ?string, 1: list<string>}
     */
    public function resolveTraceCandidates(array $nodes, string $query): array
    {
        $trimmed = trim($query);
        if (isset($nodes[$trimmed])) {
            return [$trimmed, []];
        }
        $norm = ltrim($trimmed, '\\');
        if (isset($nodes[$norm])) {
            return [$norm, []];
        }
        $lower = strtolower($norm);
        foreach (array_keys($nodes) as $id) {
            if (strtolower($id) === $lower) {
                return [$id, []];
            }
        }

        $candidates = [];
        foreach ($nodes as $id => $node) {
            $name = ltrim((string) ($node['name'] ?? ''), '\\');
            $class = is_string($node['class'] ?? null) ? ltrim($node['class'], '\\') : null;
            if (strtolower($name) === $lower || (null !== $class && strtolower($class) === $lower)) {
                $candidates[] = $id;
            }
        }
        if ([] === $candidates) {
            return [null, []];
        }
        usort($candidates, static function (string $a, string $b) use ($nodes): int {
            $pa = SymfonyGraph::KIND_PRIORITY[(string) ($nodes[$a]['kind'] ?? '')] ?? 99;
            $pb = SymfonyGraph::KIND_PRIORITY[(string) ($nodes[$b]['kind'] ?? '')] ?? 99;

            return [$pa, $a] <=> [$pb, $b];
        });

        $primary = array_shift($candidates);

        return [$primary, $candidates];
    }

    /** @param array<string, array<string, mixed>> $nodes */
    private function resolveNodeId(array $nodes, string $query): ?string
    {
        return $this->resolveTraceCandidates($nodes, $query)[0];
    }

    /**
     * @param mixed $rawBuffers
     *
     * @return array<string, string>
     */
    private function parseBuffersOption(mixed $rawBuffers): array
    {
        if (null === $rawBuffers || '' === $rawBuffers || [] === $rawBuffers) {
            return [];
        }
        $decoded = $rawBuffers;
        if (is_string($rawBuffers)) {
            try {
                $decoded = json_decode($rawBuffers, true, 64, JSON_THROW_ON_ERROR);
            } catch (\Throwable $e) {
                throw new \InvalidArgumentException('Invalid JSON for --buffers: '.$e->getMessage());
            }
        }
        if (!is_array($decoded) || ([] !== $decoded && array_is_list($decoded))) {
            throw new \InvalidArgumentException('Buffers must be a JSON object mapping project-relative paths to string contents.');
        }
        $out = [];
        foreach ($decoded as $path => $content) {
            if (!is_string($path) || '' === trim($path) || !is_string($content)) {
                throw new \InvalidArgumentException('Each buffer entry must map a non-empty project-relative path to string content.');
            }
            $out[ProjectPath::relative($path)] = $content;
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * @param array<string, string> $buffers
     *
     * @return array{0: WorkspaceModel, 1: Budget}
     */
    private function composeMultiPlaneModel(string $root, string $stateDir, array $buffers): array
    {
        $budget = new Budget(maxSteps: 10_000);
        $context = new WorkspaceContext(
            root: $root,
            stateDir: $stateDir,
            fileStore: new LocalFileSystemStore($root),
            budget: $budget,
            buffers: $buffers,
        );
        $sources = [
            new CompiledContainerFactSource(),
            new PhpAstFactSource(),
            new TwigFactSource(),
            new YamlConfigFactSource(),
            new AssetsAndTranslationsFactSource(),
            new MarkdownDocsFactSource($this->docsIndex),
            new RuntimeBrowserFactSource($this->browserDiagnostics),
        ];

        return [WorkspaceModel::compose($context, $sources), $budget];
    }

    /**
     * @param array<string, string> $buffers
     * @param array<string, mixed>  $ecosystem
     *
     * @return array<string, mixed>
     */
    private function overlayResult(string $root, string $stateDir, array $buffers, array $ecosystem): array
    {
        [$model, $budget] = $this->composeMultiPlaneModel($root, $stateDir, $buffers);
        $workerMode = true === ($ecosystem['capabilities']['worker_mode_runtime'] ?? false);

        $observers = [
            new PlaneDriftObserver(),
            new WiringIntegrityObserver(),
            new SecurityObserver(),
            new WorkerSafetyObserver($workerMode),
            new CoverageStrengthObserver(),
        ];

        $allFindings = [];
        $assessments = [];
        $completeness = $model->completeness();
        // Observers may forward the same upstream blind spots as well as their own.
        $blindSpots = [];
        foreach ($model->blindSpots() as $spot) {
            $blindSpots[spl_object_id($spot)] = $spot;
        }
        foreach ($observers as $observer) {
            $assessment = $observer->analyze($model, $budget);
            $assessments[$observer->name()] = $assessment->toArray();
            $completeness = Completeness::worst($completeness, $assessment->completeness);
            foreach ($assessment->blindSpots as $spot) {
                $blindSpots[spl_object_id($spot)] = $spot;
            }
            foreach ($assessment->findings as $finding) {
                $allFindings[] = $finding->toArray();
            }
        }

        $planes = array_map(static fn (Plane $p): string => $p->value, $model->planes());
        sort($planes, SORT_STRING);

        $planeNodeCounts = [];
        foreach (Plane::cases() as $plane) {
            $count = count($model->nodes($plane));
            if ($count > 0) {
                $planeNodeCounts[$plane->value] = $count;
            }
        }

        return [
            'status' => 'completed',
            'summary' => sprintf(
                'Composed %d plane(s) with %d buffered file(s): %d finding(s), %d blind spot(s) (completeness: %s).',
                count($planes),
                count($buffers),
                count($allFindings),
                count($blindSpots),
                $completeness->value,
            ),
            'action' => 'overlay',
            'complete' => Completeness::Complete === $completeness,
            'completeness' => $completeness->value,
            'planes' => $planes,
            'buffered_files' => array_keys($buffers),
            'plane_node_counts' => [] === $planeNodeCounts ? new \stdClass() : $planeNodeCounts,
            'effective_nodes_count' => count($model->effectiveNodes()),
            'findings_count' => count($allFindings),
            'findings' => $allFindings,
            'blind_spots' => array_map(static fn (BlindSpot $b): array => $b->toArray(), array_values($blindSpots)),
            'assessments' => $assessments,
            'budget' => $budget->toArray(),
        ];
    }

    /**
     * @param array<string, string> $buffers
     *
     * @return array<string, mixed>
     */
    private function driftResult(string $root, string $stateDir, array $buffers): array
    {
        [$model, $budget] = $this->composeMultiPlaneModel($root, $stateDir, $buffers);
        $assessment = (new PlaneDriftObserver())->analyze($model, $budget);

        $planes = array_map(static fn (Plane $p): string => $p->value, $model->planes());
        sort($planes, SORT_STRING);

        return [
            'status' => 'completed',
            'summary' => sprintf(
                'Evaluated cross-plane drift across %d plane(s): %d finding(s) (completeness: %s).',
                count($planes),
                count($assessment->findings),
                $assessment->completeness->value,
            ),
            'action' => 'drift',
            'complete' => Completeness::Complete === $assessment->completeness,
            'completeness' => $assessment->completeness->value,
            'planes' => $planes,
            'buffered_files' => array_keys($buffers),
            'findings_count' => count($assessment->findings),
            'findings' => array_map(static fn (Finding $f): array => $f->toArray(), $assessment->findings),
            'blind_spots' => array_map(static fn (BlindSpot $b): array => $b->toArray(), $assessment->blindSpots),
            'budget' => $budget->toArray(),
        ];
    }

    /**
     * @param array<string, string> $buffers
     * @param array<string, mixed>  $ecosystem
     *
     * @return array<string, mixed>
     */
    private function calibrateResult(string $root, string $stateDir, array $buffers, array $ecosystem): array
    {
        [$model, $budget] = $this->composeMultiPlaneModel($root, $stateDir, $buffers);
        $workerMode = true === ($ecosystem['capabilities']['worker_mode_runtime'] ?? false);

        $report = (new CalibrationHarness())->evaluateStandardSuite($workerMode, $budget);
        $calibrationStatus = (string) ($report['status'] ?? CalibrationHarness::STATUS_UNCALIBRATED);
        unset($report['status']);

        $planes = array_map(static fn (Plane $p): string => $p->value, $model->planes());
        sort($planes, SORT_STRING);

        return [
            'status' => 'completed',
            'summary' => sprintf(
                'Calibrated %d observer(s) against %d broken and %d valid control(s): %s (workspace completeness: %s).',
                count($report['results']),
                $report['expected_controls_count'],
                $report['valid_controls_count'],
                $calibrationStatus,
                $model->completeness()->value,
            ),
            'action' => 'calibrate',
            'calibration_status' => $calibrationStatus,
            'complete' => Completeness::Complete === $model->completeness() && true === ($report['calibrated'] ?? false),
            'completeness' => $model->completeness()->value,
            'planes' => $planes,
        ] + $report;
    }

    /** @param array<string, list<array<string, mixed>>> $outByNode */
    private function hasPermissionEdge(string $nodeId, array $outByNode): bool
    {
        foreach ($outByNode[$nodeId] ?? [] as $edge) {
            if ('requires_permission' === ($edge['kind'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, list<array<string, mixed>>> $inByNode */
    private function hasIncomingEdgeKind(string $nodeId, string $kind, array $inByNode): bool
    {
        foreach ($inByNode[$nodeId] ?? [] as $edge) {
            if (($edge['kind'] ?? null) === $kind) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $edges
     *
     * @return list<string>
     */
    private function edgeSources(array $edges, string $kind): array
    {
        $out = [];
        foreach ($edges as $e) {
            if (($e['kind'] ?? null) === $kind && is_string($e['from'] ?? null)) {
                $out[] = $e['from'];
            }
        }
        $out = array_values(array_unique($out));
        sort($out, SORT_STRING);

        return $out;
    }

    /** @param list<array<string, mixed>> $edges */
    private function firstEdgeFile(array $edges, ?string $kind = null): ?string
    {
        foreach ($edges as $e) {
            if ((null === $kind || ($e['kind'] ?? null) === $kind) && is_string($e['meta']['file'] ?? null)) {
                return $e['meta']['file'];
            }
        }

        return null;
    }

    /** @param list<array<string, mixed>> $edges */
    private function firstEdgeLine(array $edges, ?string $kind = null): ?int
    {
        foreach ($edges as $e) {
            if ((null === $kind || ($e['kind'] ?? null) === $kind) && is_int($e['meta']['line'] ?? null)) {
                return $e['meta']['line'];
            }
        }

        return null;
    }

    private function isBuiltinSymfonyEvent(string $name): bool
    {
        foreach (self::BUILTIN_EVENT_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return str_starts_with($name, 'Symfony\\');
    }

    /** @param list<array<string, mixed>> $dynamicEdges */
    private function hasDynamicKind(array $dynamicEdges, string $kind): bool
    {
        foreach ($dynamicEdges as $d) {
            if (($d['kind'] ?? null) === $kind) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function parseTargets(mixed $raw): array
    {
        if (is_array($raw)) {
            return array_values(array_filter(array_map(static fn (mixed $v): string => is_string($v) ? trim($v) : '', $raw)));
        }
        if (is_string($raw) && '' !== trim($raw)) {
            return array_values(array_filter(array_map('trim', explode(',', $raw))));
        }

        return [];
    }

    private function validatedLimit(mixed $raw, int $max): int
    {
        $limit = is_int($raw) ? $raw : (int) $raw;
        if ($limit < 1 || $limit > $max) {
            throw new \InvalidArgumentException(sprintf('Limit must be between 1 and %d.', $max));
        }

        return $limit;
    }

    private function validatedDepth(mixed $raw): int
    {
        $depth = is_int($raw) ? $raw : (int) $raw;
        if ($depth < 1 || $depth > 6) {
            throw new \InvalidArgumentException('Depth must be between 1 and 6.');
        }

        return $depth;
    }
}
