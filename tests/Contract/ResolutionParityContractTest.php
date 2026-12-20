<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\ApplicationIntelligence;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\FactSource;
use Minspec\Symple\Contract\Observation;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\Resolution;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\DocsIndex;
use Minspec\Symple\Engine\WorkspaceModel;
use Minspec\Symple\Operations;
use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\SymfonyGraph;
use Minspec\Symple\Tests\Support\ConfigGraph;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
use Minspec\Symple\Tests\Support\TestKit\CliSurfaceAdapter;
use Minspec\Symple\Tests\Support\TestKit\MateSurfaceAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ResolutionParityContractTest extends TestCase
{
    private string $directory;
    private string $root;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/symple-res-parity-'.bin2hex(random_bytes(8));
        $this->root = $this->directory.'/app';
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testAll190KindPairsObeyAuthoritativePriorityAndExplicitAmbiguity(): void
    {
        /** @var list<string> $authoritativeOrder */
        $authoritativeOrder = array_values(array_map('strval', (array) ConfigGraph::load()->ref('conf.contracts.resolution#kind_priority')));
        self::assertCount(20, $authoritativeOrder);
        self::assertEqualsCanonicalizing($authoritativeOrder, SymfonyGraph::VALID_KINDS);

        $expectedRank = array_flip($authoritativeOrder);
        self::assertSame($expectedRank, SymfonyGraph::KIND_PRIORITY, 'Production KIND_PRIORITY diverged from dev/conf/contracts/resolution.yml.');

        $symfonyGraph = new SymfonyGraph();
        $intelligence = new ApplicationIntelligence();
        $fileStore = new LocalFileSystemStore($this->root);

        $pairCount = 0;
        $totalKinds = count($authoritativeOrder);

        // Exhaustive 190-pair x 2-insertion-order proof at the pure in-memory resolution boundary
        // (eliminates 380 disk manifest writes while checking independent YAML priority order).
        for ($i = 0; $i < $totalKinds; ++$i) {
            for ($j = $i + 1; $j < $totalKinds; ++$j) {
                ++$pairCount;
                $higherKind = $authoritativeOrder[$i];
                $lowerKind = $authoritativeOrder[$j];
                $higherId = $higherKind.':shared_target';
                $lowerId = $lowerKind.':shared_target';

                $higherNode = ['id' => $higherId, 'kind' => $higherKind, 'name' => 'shared_target'];
                $lowerNode = ['id' => $lowerId, 'kind' => $lowerKind, 'name' => 'shared_target'];

                $revMap = [$lowerId => $lowerNode, $higherId => $higherNode];
                $fwdMap = [$higherId => $higherNode, $lowerId => $lowerNode];

                // 1. WorkspaceModel::resolve() must NEVER silently tie-break: always STATUS_AMBIGUOUS.
                $model = $this->modelForNodes($fileStore, $revMap);
                $resolution = $model->resolve('shared_target');
                self::assertSame(Resolution::STATUS_AMBIGUOUS, $resolution->status, sprintf('(%s, %s)', $higherKind, $lowerKind));
                self::assertNull($resolution->resolvedId);
                self::assertCount(2, $resolution->candidates);

                $disambiguated = $model->resolve('shared_target', kind: $lowerKind);
                self::assertSame(Resolution::STATUS_RESOLVED, $disambiguated->status);
                self::assertSame($lowerId, $disambiguated->resolvedId);

                // 2. SymfonyGraph and ApplicationIntelligence must both match the INDEPENDENT priority order
                //    in BOTH reverse and forward insertion orders.
                foreach (['rev' => $revMap, 'fwd' => $fwdMap] as $order => $nodesMap) {
                    [$graphPrimary, $graphRelated] = $symfonyGraph->resolveCandidates($nodesMap, 'shared_target');
                    [$tracePrimary, $traceRelated] = $intelligence->resolveTraceCandidates($nodesMap, 'shared_target');

                    self::assertSame(
                        $higherId,
                        $graphPrimary,
                        sprintf('SymfonyGraph primary violated authoritative priority for (%s, %s) [%s].', $higherKind, $lowerKind, $order),
                    );
                    self::assertSame([$lowerId], $graphRelated);
                    self::assertSame($higherId, $tracePrimary);
                    self::assertSame([$lowerId], $traceRelated);
                }
            }
        }

        self::assertSame(190, $pairCount, 'Must exhaustively test all C(20, 2) = 190 pairs.');
    }

    public function testDiscriminatingCollisionsMatchAcrossGraphTraceCliAndMate(): void
    {
        $contract = ConfigGraph::load()->data('conf.contracts.resolution');
        /** @var list<array<string, mixed>> $cases */
        $cases = (array) $contract['discriminating_collisions'];
        self::assertNotEmpty($cases);

        $this->prepareBaseFixture();
        $snapshot = new PreparationSnapshot();
        $inputsSnapshot = $snapshot->snapshot($this->root, 'vendor');
        $paths = PreparationSnapshot::pathsFor();
        $referenceSha = hash_file('sha256', $this->root.'/'.$paths['reference']);
        self::assertIsString($referenceSha);

        $operations = Operations::create();
        $adapters = [
            new CliSurfaceAdapter($operations, $this->root),
            new MateSurfaceAdapter($operations, $this->root),
        ];

        foreach ($cases as $case) {
            $query = (string) $case['query'];
            /** @var list<string> $kinds */
            $kinds = array_values(array_map('strval', (array) $case['kinds']));
            $expectedPrimary = (string) $case['expected_primary'];
            $expectedCandidates = array_values(array_map('strval', (array) $case['expected_candidates']));
            $expectedRelated = array_values(array_map('strval', (array) $case['expected_related']));

            // Test BOTH reverse (given order) and reversed order through full JSON manifest + CLI + Mate.
            $orders = [$kinds, array_reverse($kinds)];
            foreach ($orders as $orderIndex => $orderedKinds) {
                $nodes = [];
                foreach ($orderedKinds as $kind) {
                    $id = $kind.':'.$query;
                    $nodes[$id] = ['id' => $id, 'kind' => $kind, 'name' => $query];
                }
                $this->writeGraphAndManifest($nodes, $referenceSha, $inputsSnapshot);

                foreach ($adapters as $adapter) {
                    $graphEnv = $adapter->graphNode($query, includeDocs: false);
                    $graphData = $graphEnv['data'] ?? [];
                    self::assertSame('completed', $graphEnv['status'], sprintf('%s graph %s order %d', $adapter->name(), $case['id'], $orderIndex));
                    self::assertTrue($graphData['found'] ?? false);
                    self::assertTrue($graphData['ambiguous'] ?? false, sprintf('%s graph must expose ambiguous=true for %s', $adapter->name(), $case['id']));
                    self::assertSame($expectedPrimary, $graphData['node']['id'] ?? null);
                    self::assertSame($expectedCandidates, $graphData['candidates'] ?? null);
                    self::assertSame($expectedRelated, $graphData['related'] ?? null);

                    $traceEnv = $adapter->intel('trace', query: $query);
                    $traceData = $traceEnv['data'] ?? [];
                    self::assertSame('completed', $traceEnv['status'], sprintf('%s trace %s order %d', $adapter->name(), $case['id'], $orderIndex));
                    self::assertTrue($traceData['found'] ?? false);
                    self::assertTrue($traceData['ambiguous'] ?? false, sprintf('%s trace must expose explicit ambiguous=true for %s', $adapter->name(), $case['id']));
                    self::assertSame($expectedPrimary, $traceData['root']['id'] ?? null);
                    self::assertSame($expectedCandidates, $traceData['candidates'] ?? null);
                    self::assertSame($expectedRelated, $traceData['related'] ?? null);
                }
            }
        }

        // Single-node control reports ambiguous=false across both graph and trace on all surfaces.
        $control = (array) $contract['single_node_control'];
        $controlId = (string) $control['expected_id'];
        $this->writeGraphAndManifest(
            [$controlId => ['id' => $controlId, 'kind' => (string) $control['kind'], 'name' => (string) $control['query']]],
            $referenceSha,
            $inputsSnapshot,
        );
        foreach ($adapters as $adapter) {
            $singleGraph = $adapter->graphNode((string) $control['query'], includeDocs: false)['data'] ?? [];
            self::assertTrue($singleGraph['found'] ?? false);
            self::assertFalse($singleGraph['ambiguous'] ?? true);
            self::assertSame($control['expected_candidates'], $singleGraph['candidates'] ?? null);
            self::assertSame([], $singleGraph['related'] ?? null);

            $singleTrace = $adapter->intel('trace', query: (string) $control['query'])['data'] ?? [];
            self::assertTrue($singleTrace['found'] ?? false);
            self::assertFalse($singleTrace['ambiguous'] ?? true);
            self::assertSame($control['expected_candidates'], $singleTrace['candidates'] ?? null);
            self::assertSame([], $singleTrace['related'] ?? null);
        }
    }

    public function testDocsIndexReferencesForTargetsExpandsAllTwentySemanticKinds(): void
    {
        file_put_contents($this->root.'/composer.json', json_encode(['name' => 'acme/docs-parity'], JSON_THROW_ON_ERROR)."\n");

        /** @var array<string, array{target: string, bare_span: string}> $cases */
        $cases = (array) ConfigGraph::load()->ref('conf.contracts.resolution#docs_target_expansion');

        self::assertCount(20, $cases);
        self::assertEqualsCanonicalizing(SymfonyGraph::VALID_KINDS, array_keys($cases));

        mkdir($this->root.'/docs', 0777, true);
        $idx = 1;
        foreach ($cases as $kind => $case) {
            $doc = sprintf("# Entry %02d\n\nRef `%s`.\n", $idx++, $case['bare_span']);
            file_put_contents($this->root.'/docs/'.$kind.'.md', $doc);
        }

        $docsIndex = new DocsIndex();
        foreach ($cases as $kind => $case) {
            $hits = $docsIndex->referencesForTargets($this->root, [$case['target']]);
            $expectedFile = 'docs/'.$kind.'.md';
            $matchingHit = null;
            foreach ($hits as $hit) {
                if (($hit['file'] ?? null) === $expectedFile) {
                    $matchingHit = $hit;
                    break;
                }
            }
            self::assertNotNull(
                $matchingHit,
                sprintf(
                    'DocsIndex::referencesForTargets() failed to match bare code span `%s` in %s for target %s.',
                    $case['bare_span'],
                    $expectedFile,
                    $case['target'],
                ),
            );
            self::assertContains($case['target'], $matchingHit['matched_targets']);
            self::assertContains('code_span', $matchingHit['match_kinds']);
        }
    }

    /** @param array<string, array<string, mixed>> $nodes */
    private function modelForNodes(LocalFileSystemStore $fileStore, array $nodes): WorkspaceModel
    {
        $source = new class ($nodes) implements FactSource {
            /** @param array<string, array<string, mixed>> $nodes */
            public function __construct(private readonly array $nodes)
            {
            }

            public function name(): string
            {
                return 'pair_source';
            }

            public function plane(): Plane
            {
                return Plane::Compiled;
            }

            public function observe(WorkspaceContext $context): Observation
            {
                return new Observation(
                    source: $this->name(),
                    plane: Plane::Compiled,
                    completeness: Completeness::Complete,
                    freshnessToken: 'pair-tok',
                    nodes: $this->nodes,
                );
            }
        };

        return WorkspaceModel::compose(
            new WorkspaceContext(
                root: $this->root,
                stateDir: '.symple',
                fileStore: $fileStore,
                budget: new Budget(maxSteps: 100),
            ),
            [$source],
        );
    }

    private function prepareBaseFixture(): void
    {
        (new PreparedWorkspaceFixture($this->root))
            ->writeBaseSkeleton('acme/res-parity', composerOverrides: ['autoload' => []])
            ->publishPrepared(publishGraph: false, preparationId: str_repeat('b', 32));
    }

    /**
     * @param array<string, array<string, mixed>>           $nodes
     * @param array{sha256: string, files: int, bytes: int} $inputsSnapshot
     */
    private function writeGraphAndManifest(array $nodes, string $referenceSha, array $inputsSnapshot): void
    {
        (new PreparedWorkspaceFixture($this->root))->publishRawGraph(
            nodes: $nodes,
            referenceSha256: $referenceSha,
            inputsSnapshot: $inputsSnapshot,
            preparationId: str_repeat('b', 32),
        );
    }
}
