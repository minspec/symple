<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\ApplicationIntelligence;
use Minspec\Symple\Contract\Resolution;
use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\SymfonyGraph;
use Minspec\Symple\Tests\Support\ConfigGraph;
use Minspec\Symple\Tests\Support\FakeSources;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
use Minspec\Symple\Tests\Support\SurfaceDriver;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;

final class ResolutionParityContractTest extends TestCase
{
    private TempWorkspace $workspace;

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('symple-res-parity');
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public function testStrictTotalOrderAcrossAllTwentyKindsAndWorkspaceModelAmbiguity(): void
    {
        /** @var list<string> $authoritativeOrder */
        $authoritativeOrder = array_values(array_map('strval', (array) ConfigGraph::load()->ref('conf.contracts.resolution#kind_priority')));
        self::assertCount(20, $authoritativeOrder);
        self::assertEqualsCanonicalizing($authoritativeOrder, SymfonyGraph::VALID_KINDS);
        self::assertSame(array_flip($authoritativeOrder), SymfonyGraph::KIND_PRIORITY);

        $symfonyGraph = new SymfonyGraph();
        $intelligence = new ApplicationIntelligence();

        // 1. All 19 adjacent rank pairs in reverse + forward insertion order prove strict transitivity in O(N).
        for ($i = 0; $i < count($authoritativeOrder) - 1; ++$i) {
            $higherKind = $authoritativeOrder[$i];
            $lowerKind = $authoritativeOrder[$i + 1];
            $higherId = $higherKind.':shared_target';
            $lowerId = $lowerKind.':shared_target';
            $higherNode = ['id' => $higherId, 'kind' => $higherKind, 'name' => 'shared_target'];
            $lowerNode = ['id' => $lowerId, 'kind' => $lowerKind, 'name' => 'shared_target'];

            $revMap = [$lowerId => $lowerNode, $higherId => $higherNode];
            $fwdMap = [$higherId => $higherNode, $lowerId => $lowerNode];

            $model = FakeSources::modelForNodes($revMap);
            $resolution = $model->resolve('shared_target');
            self::assertSame(Resolution::STATUS_AMBIGUOUS, $resolution->status, sprintf('(%s, %s)', $higherKind, $lowerKind));
            self::assertNull($resolution->resolvedId);
            self::assertCount(2, $resolution->candidates);

            $disambiguated = $model->resolve('shared_target', kind: $lowerKind);
            self::assertSame(Resolution::STATUS_RESOLVED, $disambiguated->status);
            self::assertSame($lowerId, $disambiguated->resolvedId);

            foreach ([$revMap, $fwdMap] as $nodesMap) {
                self::assertSame([$higherId, [$lowerId]], $symfonyGraph->resolveCandidates($nodesMap, 'shared_target'));
                self::assertSame([$higherId, [$lowerId]], $intelligence->resolveTraceCandidates($nodesMap, 'shared_target'));
            }
        }

        // 2. Full 20-way simultaneous collision in both reverse and forward insertion orders.
        $expectedAllIds = array_map(static fn (string $k): string => $k.':mega_target', $authoritativeOrder);
        $fwdAll = [];
        foreach ($authoritativeOrder as $kind) {
            $id = $kind.':mega_target';
            $fwdAll[$id] = ['id' => $id, 'kind' => $kind, 'name' => 'mega_target'];
        }
        $revAll = array_reverse($fwdAll, true);
        foreach ([$revAll, $fwdAll] as $allMap) {
            [$gPrimary, $gRelated] = $symfonyGraph->resolveCandidates($allMap, 'mega_target');
            [$tPrimary, $tRelated] = $intelligence->resolveTraceCandidates($allMap, 'mega_target');
            self::assertSame($expectedAllIds, [$gPrimary, ...$gRelated]);
            self::assertSame($expectedAllIds, [$tPrimary, ...$tRelated]);
        }
    }

    public function testDiscriminatingCollisionsAndUniqueControlMatchAcrossCliAndMate(): void
    {
        $contract = ConfigGraph::load()->data('conf.contracts.resolution');
        /** @var list<array<string, mixed>> $cases */
        $cases = (array) $contract['discriminating_collisions'];
        self::assertNotEmpty($cases);

        $fixture = (new PreparedWorkspaceFixture($this->workspace->root))
            ->writeBaseSkeleton('acme/res-parity', composerOverrides: ['autoload' => []]);
        $fixture->publishPrepared(publishGraph: false, preparationId: str_repeat('b', 32));

        $paths = PreparationSnapshot::pathsFor();
        $referenceSha = hash_file('sha256', $this->workspace->path($paths['reference']));
        self::assertIsString($referenceSha);
        $inputsSnapshot = (new PreparationSnapshot())->snapshot($this->workspace->root, 'vendor');
        $driver = new SurfaceDriver($this->workspace->root);

        foreach ($cases as $case) {
            $query = (string) $case['query'];
            /** @var list<string> $kinds */
            $kinds = array_values(array_map('strval', (array) $case['kinds']));
            $expectedPrimary = (string) $case['expected_primary'];
            $expectedCandidates = array_values(array_map('strval', (array) $case['expected_candidates']));
            $expectedRelated = array_values(array_map('strval', (array) $case['expected_related']));

            $nodes = [];
            foreach ($kinds as $kind) {
                $id = $kind.':'.$query;
                $nodes[$id] = ['id' => $id, 'kind' => $kind, 'name' => $query];
            }
            $fixture->publishRawGraph($nodes, referenceSha256: $referenceSha, inputsSnapshot: $inputsSnapshot);

            $graph = $driver->assertCliMateParity(
                'graph',
                ['action' => 'node', 'query' => $query, '--no-docs' => true],
                'graph',
                ['action' => 'node', 'query' => $query, 'includeDocs' => false],
                expectedExitCode: 0,
            )['cli']['data'];
            self::assertTrue($graph['found'] ?? false);
            self::assertTrue($graph['ambiguous'] ?? false);
            self::assertSame($expectedPrimary, $graph['node']['id'] ?? null);
            self::assertSame($expectedCandidates, $graph['candidates'] ?? null);
            self::assertSame($expectedRelated, $graph['related'] ?? null);

            $trace = $driver->assertCliMateParity(
                'intel',
                ['action' => 'trace', 'query' => $query],
                'intel',
                ['action' => 'trace', 'query' => $query],
                expectedExitCode: 0,
            )['cli']['data'];
            self::assertTrue($trace['found'] ?? false);
            self::assertTrue($trace['ambiguous'] ?? false);
            self::assertSame($expectedPrimary, $trace['root']['id'] ?? null);
            self::assertSame($expectedCandidates, $trace['candidates'] ?? null);
            self::assertSame($expectedRelated, $trace['related'] ?? null);
        }

        // Single-node control reports ambiguous=false across both graph and trace on CLI & Mate.
        $control = (array) $contract['single_node_control'];
        $controlId = (string) $control['expected_id'];
        $fixture->publishRawGraph(
            [$controlId => ['id' => $controlId, 'kind' => (string) $control['kind'], 'name' => (string) $control['query']]],
            referenceSha256: $referenceSha,
            inputsSnapshot: $inputsSnapshot,
        );
        $singleGraph = $driver->assertCliMateParity(
            'graph',
            ['action' => 'node', 'query' => (string) $control['query'], '--no-docs' => true],
            'graph',
            ['action' => 'node', 'query' => (string) $control['query'], 'includeDocs' => false],
            expectedExitCode: 0,
        )['cli']['data'];
        self::assertFalse($singleGraph['ambiguous'] ?? true);
        self::assertSame($control['expected_candidates'], $singleGraph['candidates'] ?? null);
        self::assertSame([], $singleGraph['related'] ?? null);

        $singleTrace = $driver->assertCliMateParity(
            'intel',
            ['action' => 'trace', 'query' => (string) $control['query']],
            'intel',
            ['action' => 'trace', 'query' => (string) $control['query']],
            expectedExitCode: 0,
        )['cli']['data'];
        self::assertFalse($singleTrace['ambiguous'] ?? true);
        self::assertSame($control['expected_candidates'], $singleTrace['candidates'] ?? null);
        self::assertSame([], $singleTrace['related'] ?? null);
    }
}
