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
use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\SymfonyGraph;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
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

    public function testAll190KindPairsAreAmbiguousInWorkspaceModelAndAgreeAcrossGraphAndIntelligence(): void
    {
        $kinds = SymfonyGraph::VALID_KINDS;
        self::assertCount(20, $kinds);

        $this->prepareBaseFixture();
        $snapshot = new PreparationSnapshot();
        $inputsSnapshot = $snapshot->snapshot($this->root, 'vendor');
        $paths = PreparationSnapshot::pathsFor();
        $referenceSha = hash_file('sha256', $this->root.'/'.$paths['reference']);
        self::assertIsString($referenceSha);

        $symfonyGraph = new SymfonyGraph();
        $intelligence = new ApplicationIntelligence();
        $fileStore = new LocalFileSystemStore($this->root);

        $pairCount = 0;
        $totalKinds = count($kinds);

        for ($i = 0; $i < $totalKinds; ++$i) {
            for ($j = $i + 1; $j < $totalKinds; ++$j) {
                ++$pairCount;
                $kindA = $kinds[$i];
                $kindB = $kinds[$j];
                $idA = $kindA.':shared_target';
                $idB = $kindB.':shared_target';

                $nodeA = ['id' => $idA, 'kind' => $kindA, 'name' => 'shared_target'];
                $nodeB = ['id' => $idB, 'kind' => $kindB, 'name' => 'shared_target'];

                // 1. WorkspaceModel::resolve() must NEVER silently tie-break: always STATUS_AMBIGUOUS.
                $nodesForModel = [$idB => $nodeB, $idA => $nodeA];
                $source = new class ($nodesForModel) implements FactSource {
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

                $context = new WorkspaceContext(
                    root: $this->root,
                    stateDir: '.symple',
                    fileStore: $fileStore,
                    budget: new Budget(maxSteps: 100),
                );
                $model = WorkspaceModel::compose($context, [$source]);

                $resolution = $model->resolve('shared_target');
                self::assertSame(
                    Resolution::STATUS_AMBIGUOUS,
                    $resolution->status,
                    sprintf('WorkspaceModel::resolve must report AMBIGUOUS for pair (%s, %s).', $kindA, $kindB),
                );
                self::assertTrue($resolution->isAmbiguous());
                self::assertFalse($resolution->isResolved());
                self::assertNull($resolution->resolvedId, sprintf('resolvedId must be null on ambiguity for (%s, %s).', $kindA, $kindB));
                self::assertNull($resolution->node);

                $candidateIds = array_map(
                    static fn (mixed $c): string => is_array($c) ? (string) ($c['id'] ?? '') : (string) $c,
                    $resolution->candidates,
                );
                self::assertCount(2, $candidateIds, sprintf('Both candidates must be returned for (%s, %s).', $kindA, $kindB));
                self::assertContains($idA, $candidateIds);
                self::assertContains($idB, $candidateIds);

                // Explicit kind disambiguates cleanly.
                $disambiguated = $model->resolve('shared_target', kind: $kindA);
                self::assertSame(Resolution::STATUS_RESOLVED, $disambiguated->status);
                self::assertTrue($disambiguated->isResolved());
                self::assertSame($idA, $disambiguated->resolvedId);

                // 2. SymfonyGraph (node) & ApplicationIntelligence (trace) MUST agree 100% regardless of JSON order.
                // Test BOTH insertion orders (forward [A, B] and reverse [B, A]) to prevent insertion-order cheating!
                $this->writeGraphAndManifest([$idB => $nodeB, $idA => $nodeA], $referenceSha, $inputsSnapshot);
                $graphRev = $symfonyGraph->query($this->root, action: 'node', query: 'shared_target', includeDocs: false);
                $traceRev = $intelligence->query($this->root, action: 'trace', options: ['query' => 'shared_target']);

                self::assertSame('completed', $graphRev['status']);
                self::assertTrue($graphRev['found']);
                self::assertTrue(
                    $graphRev['ambiguous'] ?? false,
                    sprintf('SymfonyGraph must report ambiguous=true for colliding pair (%s, %s).', $kindA, $kindB),
                );
                self::assertIsArray($graphRev['candidates'] ?? null);
                self::assertCount(2, $graphRev['candidates']);
                self::assertSame($graphRev['node']['id'], $graphRev['candidates'][0]);
                self::assertContains($idA, $graphRev['candidates']);
                self::assertContains($idB, $graphRev['candidates']);

                self::assertSame('completed', $traceRev['status']);
                self::assertTrue($traceRev['found']);
                self::assertSame(
                    $graphRev['node']['id'],
                    $traceRev['root']['id'],
                    sprintf(
                        'SymfonyGraph (%s) and ApplicationIntelligence::trace (%s) disagreed on pair (%s, %s) in reverse order.',
                        (string) ($graphRev['node']['id'] ?? 'null'),
                        (string) ($traceRev['root']['id'] ?? 'null'),
                        $kindA,
                        $kindB,
                    ),
                );

                $this->writeGraphAndManifest([$idA => $nodeA, $idB => $nodeB], $referenceSha, $inputsSnapshot);
                $graphFwd = $symfonyGraph->query($this->root, action: 'node', query: 'shared_target', includeDocs: false);
                $traceFwd = $intelligence->query($this->root, action: 'trace', options: ['query' => 'shared_target']);

                self::assertSame(
                    $graphRev['node']['id'],
                    $graphFwd['node']['id'],
                    sprintf('SymfonyGraph primary changed with insertion order for pair (%s, %s).', $kindA, $kindB),
                );
                self::assertSame(
                    $graphRev['candidates'],
                    $graphFwd['candidates'],
                    sprintf('SymfonyGraph candidates order changed with insertion order for pair (%s, %s).', $kindA, $kindB),
                );
                self::assertSame(
                    $graphFwd['node']['id'],
                    $traceFwd['root']['id'],
                    sprintf('SymfonyGraph and ApplicationIntelligence disagreed in forward order for (%s, %s).', $kindA, $kindB),
                );
            }
        }

        self::assertSame(190, $pairCount, 'Must exhaustively test all C(20, 2) = 190 pairs.');

        // Non-colliding single node reports ambiguous=false.
        $this->writeGraphAndManifest(
            ['route:unique_only' => ['id' => 'route:unique_only', 'kind' => 'route', 'name' => 'unique_only']],
            $referenceSha,
            $inputsSnapshot,
        );
        $single = $symfonyGraph->query($this->root, action: 'node', query: 'unique_only', includeDocs: false);
        self::assertTrue($single['found']);
        self::assertFalse($single['ambiguous'] ?? true);
    }

    public function testDocsIndexReferencesForTargetsExpandsAllTwentySemanticKinds(): void
    {
        file_put_contents($this->root.'/composer.json', json_encode(['name' => 'acme/docs-parity'], JSON_THROW_ON_ERROR)."\n");

        /** @var array<string, array{target: string, bare_span: string}> $cases */
        $cases = [
            'service' => ['target' => 'service:App\\Billing\\PaymentGateway', 'bare_span' => 'PaymentGateway'],
            'symbol' => ['target' => 'symbol:App\\Order\\OrderController::checkout', 'bare_span' => 'OrderController::checkout'],
            'route' => ['target' => 'route:order_checkout', 'bare_span' => 'order_checkout'],
            'template' => ['target' => 'template:order/checkout.html.twig', 'bare_span' => 'order/checkout.html.twig'],
            'event' => ['target' => 'event:App\\Event\\OrderSubmittedEvent', 'bare_span' => 'OrderSubmittedEvent'],
            'command' => ['target' => 'command:app:reconcile-orders', 'bare_span' => 'app:reconcile-orders'],
            'message' => ['target' => 'message:App\\Message\\DispatchShipment', 'bare_span' => 'DispatchShipment'],
            'attribute' => ['target' => 'attribute:App\\Security\\Attribute\\RequireTenant', 'bare_span' => 'RequireTenant'],
            'entity' => ['target' => 'entity:App\\Entity\\InvoiceRecord', 'bare_span' => 'InvoiceRecord'],
            'permission' => ['target' => 'permission:ROLE_BILLING_AUDITOR', 'bare_span' => 'ROLE_BILLING_AUDITOR'],
            'form' => ['target' => 'form:App\\Form\\CheckoutAddressType', 'bare_span' => 'CheckoutAddressType'],
            'component' => ['target' => 'component:OrderSummaryCard', 'bare_span' => 'OrderSummaryCard'],
            'config' => ['target' => 'config:config/packages/messenger.yaml#framework.messenger', 'bare_span' => 'framework.messenger'],
            'parameter' => ['target' => 'parameter:app.billing_currency', 'bare_span' => 'app.billing_currency'],
            'translation' => ['target' => 'translation:messages:checkout.submit', 'bare_span' => 'checkout.submit'],
            'stimulus' => ['target' => 'stimulus:checkout', 'bare_span' => 'checkout'],
            'workflow' => ['target' => 'workflow:order_lifecycle', 'bare_span' => 'order_lifecycle'],
            'firewall' => ['target' => 'firewall:main', 'bare_span' => 'main'],
            'env_var' => ['target' => 'env_var:STRIPE_KEY', 'bare_span' => 'STRIPE_KEY'],
            'test' => ['target' => 'test:App\\Tests\\OrderCheckoutTest', 'bare_span' => 'OrderCheckoutTest'],
        ];

        self::assertCount(20, $cases);
        self::assertEqualsCanonicalizing(SymfonyGraph::VALID_KINDS, array_keys($cases));

        mkdir($this->root.'/docs', 0777, true);
        $idx = 1;
        foreach ($cases as $kind => $case) {
            // Heading is deliberately generic so only the bare/short code span can match!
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
