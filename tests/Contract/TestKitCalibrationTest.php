<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\Adapter\Source\RuntimeBrowserFactSource;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\EditIntent;
use Minspec\Symple\Contract\FileWrite;
use Minspec\Symple\Contract\PatchPlan;
use Minspec\Symple\Contract\TransactionResult;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Engine\CalibrationHarness;
use Minspec\Symple\Engine\PatchTransaction;
use Minspec\Symple\Operations;
use Minspec\Symple\Tests\Support\ConfigGraph;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
use Minspec\Symple\Tests\Support\TestKit\CalibrationContractEvaluator;
use Minspec\Symple\Tests\Support\TestKit\CliSurfaceAdapter;
use Minspec\Symple\Tests\Support\TestKit\ContractVerdict;
use Minspec\Symple\Tests\Support\TestKit\FaultWitnessRunner;
use Minspec\Symple\Tests\Support\TestKit\OverlayContractEvaluator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Test-kit fault-witness calibration for Symple's PHP behavioral contracts.
 *
 * Proves that each high-value guarantee (overlay drift, runtime route attribution,
 * observer calibration, and unfinalized commit recovery) passes on healthy behavior
 * and classifies deliberately planted faults as `caught_fault`.
 */
final class TestKitCalibrationTest extends TestCase
{
    private string $directory;
    private string $root;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/symple-witness-'.bin2hex(random_bytes(8));
        $this->root = $this->directory.'/app';
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testOverlayDriftFaultWitnessesCatchMissingFindingsAndSwappedTargets(): void
    {
        $diskController = <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Controller;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
final class OrderController extends AbstractController
{
    #[Route('/checkout', name: 'order_checkout', methods: ['GET'])]
    public function checkout(): Response
    {
        return $this->render('order/nav.html.twig');
    }
}
PHP;
        (new PreparedWorkspaceFixture($this->root))
            ->writeBaseSkeleton('acme/witness-overlay', [
                ['name' => 'symfony/framework-bundle', 'version' => '8.0.5'],
                ['name' => 'symfony/twig-bundle', 'version' => '8.0.5'],
            ])
            ->writeFiles([
                'src/Controller/OrderController.php' => $diskController,
                'templates/order/nav.html.twig' => "<a href=\"{{ path('order_checkout') }}\">Checkout</a>\n",
                'var/symple/browser-diagnostics.json' => json_encode([
                    'version' => 1,
                    'responses' => [[
                        'requestId' => 1,
                        'method' => 'GET',
                        'url' => 'http://localhost/checkout',
                        'turboFrame' => null,
                        'token' => 'tok200wit',
                        'status' => 200,
                    ]],
                    'requestFailures' => [],
                    'pageErrors' => [],
                ], JSON_THROW_ON_ERROR)."\n",
            ])
            ->publishPrepared(
                container: [
                    'definitions' => [
                        'App\\Controller\\OrderController' => [
                            'class' => 'App\\Controller\\OrderController',
                            'arguments' => [],
                            'tags' => [],
                        ],
                    ],
                    'aliases' => [],
                ],
                publishGraph: true,
                routes: [
                    'order_checkout' => [
                        'path' => '/checkout',
                        'method' => 'GET',
                        'host' => 'ANY',
                        'scheme' => 'ANY',
                        'defaults' => ['_controller' => 'App\\Controller\\OrderController::checkout'],
                    ],
                ],
                preparationId: str_repeat('c', 32),
            );

        $buffersJson = json_encode([
            'src/Controller/OrderController.php' => str_replace("name: 'order_checkout'", "name: 'billing_checkout'", $diskController),
        ], JSON_THROW_ON_ERROR);

        $cli = new CliSurfaceAdapter(Operations::create(), $this->root);
        $healthyOverlay = (array) ($cli->intel('overlay', buffersJson: $buffersJson)['data'] ?? []);

        $evaluator = new OverlayContractEvaluator();
        $runner = new FaultWitnessRunner();

        // Non-brittleness control: rewording English prose must NOT break structured verification.
        $reworded = $healthyOverlay;
        foreach ($reworded['findings'] as &$finding) {
            $finding['message'] = 'Reworded prose without keywords.';
        }
        unset($finding);

        // Witness 1: empty public findings while retaining nested assessments.
        $emptied = $healthyOverlay;
        $emptied['findings'] = [];
        $r1 = $runner->classify(
            'empty_overlay_findings',
            control: static fn (): ContractVerdict => $evaluator->evaluate($healthyOverlay),
            faulty: static fn (): ContractVerdict => $evaluator->evaluate($emptied),
            expectedViolation: 'MISSING_OVERLAY_FINDING',
            unaffected: ['reworded_prose' => static fn (): ContractVerdict => $evaluator->evaluate($reworded)],
        );
        self::assertSame('caught_fault', $r1['classification'], json_encode($r1));

        // Witness 2: preserve prose while swapping target/planes.
        $swapped = $healthyOverlay;
        foreach ($swapped['findings'] as &$item) {
            if (($item['category'] ?? null) === 'plane_drift' && ($item['evidence']['change'] ?? null) === 'removed_in_buffer') {
                $item['target'] = 'route:wrong_target';
            }
        }
        unset($item);
        $r2 = $runner->classify(
            'swapped_overlay_target',
            control: static fn (): ContractVerdict => $evaluator->evaluate($healthyOverlay),
            faulty: static fn (): ContractVerdict => $evaluator->evaluate($swapped),
            expectedViolation: 'WRONG_OVERLAY_TARGET_OR_PLANES',
            unaffected: ['reworded_prose' => static fn (): ContractVerdict => $evaluator->evaluate($reworded)],
        );
        self::assertSame('caught_fault', $r2['classification'], json_encode($r2));
    }

    public function testRuntimeRoute405FaultWitnessIsCaught(): void
    {
        (new PreparedWorkspaceFixture($this->root))
            ->writeBaseSkeleton('acme/witness-route')
            ->writeFiles([
                'var/symple/browser-diagnostics.json' => json_encode([
                    'version' => 1,
                    'responses' => [[
                        'requestId' => 1,
                        'method' => 'POST',
                        'url' => 'http://localhost/checkout',
                        'turboFrame' => null,
                        'token' => 'tok405wit',
                        'status' => 405,
                    ]],
                    'requestFailures' => [],
                    'pageErrors' => [],
                ], JSON_THROW_ON_ERROR)."\n",
            ])
            ->publishPrepared(
                publishGraph: true,
                routes: [
                    'order_checkout' => [
                        'path' => '/checkout',
                        'method' => 'GET',
                        'host' => 'ANY',
                        'scheme' => 'ANY',
                        'defaults' => ['_controller' => 'App\\Controller\\OrderController::checkout'],
                    ],
                ],
                preparationId: str_repeat('e', 32),
            );

        $judgePost405 = static function (array $facts): ContractVerdict {
            foreach ($facts as $fact) {
                if ('observed_route' === ($fact['relation'] ?? null) && Certainty::Proven->value === ($fact['certainty'] ?? null)) {
                    return ContractVerdict::fail(
                        'FALSE_PROVEN_ON_METHOD_MISMATCH',
                        '405 POST on GET-only route was falsely attributed as Proven.',
                        ['fact' => $fact],
                    );
                }
            }

            return ContractVerdict::pass('405 POST was not attributed as Proven.');
        };

        $context = new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->root),
            budget: new Budget(maxSteps: 100),
        );
        $realObs = (new RuntimeBrowserFactSource())->observe($context);
        $realFacts = array_map(static fn ($f): array => $f->toArray(), $realObs->facts);

        // Faulty path-only fallback adapter labeling 405 POST as Proven.
        $faultyPathOnlyFacts = [[
            'subject' => 'http:POST:/checkout',
            'relation' => 'observed_route',
            'object' => 'route:order_checkout',
            'certainty' => Certainty::Proven->value,
        ]];

        $report = (new FaultWitnessRunner())->classify(
            'post_405_false_proven',
            control: static fn (): ContractVerdict => $judgePost405($realFacts),
            faulty: static fn (): ContractVerdict => $judgePost405($faultyPathOnlyFacts),
            expectedViolation: 'FALSE_PROVEN_ON_METHOD_MISMATCH',
        );
        self::assertSame('caught_fault', $report['classification'], json_encode($report));
    }

    public function testCalibrationControlFaultWitnessesAndHealthyExtraControl(): void
    {
        $realReport = (new CalibrationHarness())->evaluateStandardSuite(workerMode: true, budget: new Budget(maxSteps: 500));
        $evaluator = new CalibrationContractEvaluator();
        $runner = new FaultWitnessRunner();

        // Healthy alternative with extra valid controls MUST pass without brittleness.
        $extraValid = $realReport;
        $extraValid['valid_controls_count'] = (int) $realReport['valid_controls_count'] + 2;
        $extraValid['results']['security']['valid_controls_count'] = (int) $realReport['results']['security']['valid_controls_count'] + 2;

        // Fault 1: orphan control assigned to nonexistent observer.
        $withOrphan = $realReport;
        $withOrphan['orphan_controls'] = [['observer' => 'ghost_observer', 'category' => 'security', 'target' => 'route:x']];
        $r1 = $runner->classify(
            'orphan_calibration_control',
            control: static fn (): ContractVerdict => $evaluator->evaluateStandardReport($realReport),
            faulty: static fn (): ContractVerdict => $evaluator->evaluateStandardReport($withOrphan),
            expectedViolation: 'ORPHAN_CALIBRATION_CONTROL',
            unaffected: ['extra_valid_controls' => static fn (): ContractVerdict => $evaluator->evaluateStandardReport($extraValid)],
        );
        self::assertSame('caught_fault', $r1['classification'], json_encode($r1));

        // Fault 2: production observer missing any valid control (valid_controls_count = 0).
        $missingValid = $realReport;
        $missingValid['results']['security']['valid_controls_count'] = 0;
        $r2 = $runner->classify(
            'missing_observer_valid_control',
            control: static fn (): ContractVerdict => $evaluator->evaluateStandardReport($realReport),
            faulty: static fn (): ContractVerdict => $evaluator->evaluateStandardReport($missingValid),
            expectedViolation: 'MISSING_VALID_CONTROL',
            unaffected: ['extra_valid_controls' => static fn (): ContractVerdict => $evaluator->evaluateStandardReport($extraValid)],
        );
        self::assertSame('caught_fault', $r2['classification'], json_encode($r2));
    }

    public function testTransactionInterveningEditFaultWitnessIsCaught(): void
    {
        mkdir($this->root.'/src', 0777, true);
        $origA = "<?php\n// A original\n";
        $origB = "<?php\n// B original\n";
        $origC = "<?php\n// C original\n";
        $newA = "<?php\n// A committed\n";
        $newB = "<?php\n// B committed\n";
        $newC = "<?php\n// C committed\n";
        file_put_contents($this->root.'/src/A.php', $origA);
        file_put_contents($this->root.'/src/B.php', $origB);
        file_put_contents($this->root.'/src/C.php', $origC);

        $store = FaultInjectingFileStore::forRoot($this->root);
        // Write #1 = pre-commit journal, #2 = A, #3 = B, #4 = C, #5 = committed journal marker.
        $store->failWriteOnCall(5, 'ENOSPC finalizing journal');
        $store->failRemoveOnCall(1, 'EACCES removing journal');

        $plan = new PatchPlan(
            intent: new EditIntent(action: 'witness_tx', from: 'old', to: 'new'),
            writes: [
                new FileWrite(path: 'src/A.php', layer: 'php', beforeSha256: hash('sha256', $origA), afterContent: $newA),
                new FileWrite(path: 'src/B.php', layer: 'php', beforeSha256: hash('sha256', $origB), afterContent: $newB),
                new FileWrite(path: 'src/C.php', layer: 'php', beforeSha256: hash('sha256', $origC), afterContent: $newC),
            ],
            moves: [],
            conflicts: [],
            blindSpots: [],
            verifiedSyntax: true,
        );

        $tx = new PatchTransaction($store);
        $committed = $tx->commit($plan);
        self::assertSame(TransactionResult::STATUS_COMMIT_UNFINALIZED, $committed->status);
        self::assertNotNull($committed->journalPath);

        // Developer makes an intervening edit on C before recovery.
        $laterEditC = "<?php\n// C later developer edit\n";
        file_put_contents($this->root.'/src/C.php', $laterEditC);

        $store->clearFaults();
        $freshTx = new PatchTransaction($store);
        $firstRecovery = $freshTx->recover($committed->journalPath);
        $repeatRecovery = $freshTx->recover($committed->journalPath);

        self::assertSame(TransactionResult::STATUS_ROLLBACK_FAILED, $firstRecovery->status);
        self::assertSame(TransactionResult::STATUS_ROLLBACK_FAILED, $repeatRecovery->status);

        $judgeDisk = static function (array $filesOnDisk) use ($newA, $newB, $laterEditC): ContractVerdict {
            if (($filesOnDisk['src/A.php'] ?? null) !== $newA || ($filesOnDisk['src/B.php'] ?? null) !== $newB) {
                return ContractVerdict::fail(
                    'COMMITTED_SIBLING_REVERTED',
                    'Recovery reverted already-committed sibling file(s) after an intervening edit.',
                    ['files' => $filesOnDisk],
                );
            }
            if (($filesOnDisk['src/C.php'] ?? null) !== $laterEditC) {
                return ContractVerdict::fail(
                    'INTERVENING_EDIT_OVERWRITTEN',
                    'Recovery overwrote the developer edit on C.',
                    ['files' => $filesOnDisk],
                );
            }

            return ContractVerdict::pass('Committed siblings and intervening developer edit preserved.');
        };

        $actualDisk = [
            'src/A.php' => file_get_contents($this->root.'/src/A.php'),
            'src/B.php' => file_get_contents($this->root.'/src/B.php'),
            'src/C.php' => file_get_contents($this->root.'/src/C.php'),
        ];
        // Defective recovery that rolled back A and B while refusing C.
        $defectiveDisk = [
            'src/A.php' => $origA,
            'src/B.php' => $origB,
            'src/C.php' => $laterEditC,
        ];

        $report = (new FaultWitnessRunner())->classify(
            'unfinalized_commit_sibling_rollback',
            control: static fn (): ContractVerdict => $judgeDisk($actualDisk),
            faulty: static fn (): ContractVerdict => $judgeDisk($defectiveDisk),
            expectedViolation: 'COMMITTED_SIBLING_REVERTED',
        );
        self::assertSame('caught_fault', $report['classification'], json_encode($report));
        self::assertNotEmpty(ConfigGraph::load()->ref('conf.contracts.calibration#fault_witnesses'));
    }
}
