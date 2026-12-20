<?php

declare(strict_types=1);

namespace Minspec\Symple\Engine;

use Minspec\Symple\Adapter\Observer\CoverageStrengthObserver;
use Minspec\Symple\Adapter\Observer\PlaneDriftObserver;
use Minspec\Symple\Adapter\Observer\SecurityObserver;
use Minspec\Symple\Adapter\Observer\WiringIntegrityObserver;
use Minspec\Symple\Adapter\Observer\WorkerSafetyObserver;
use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Fact;
use Minspec\Symple\Contract\FactSource;
use Minspec\Symple\Contract\FileStore;
use Minspec\Symple\Contract\Observation;
use Minspec\Symple\Contract\Observer;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;

/**
 * Independent observer calibration harness that evaluates competing Observers
 * against known-broken and known-valid controls under a shared monotonic Budget,
 * catching noisy false positives, dishonest silent skips, and uncalibrated empty runs.
 */
final class CalibrationHarness
{
    public const STATUS_CALIBRATED = 'calibrated';
    public const STATUS_FAILED = 'failed';
    public const STATUS_UNCALIBRATED = 'uncalibrated';

    /**
     * @param list<Observer>                                                     $observers
     * @param list<array{category: string, target: string, observer?: string}>   $expectedBrokenControls
     * @param list<array{category: string, target: string, observer?: string}>   $validControls
     *
     * @return array<string, mixed>
     */
    public function evaluate(
        WorkspaceModel $model,
        array $observers,
        array $expectedBrokenControls,
        array $validControls,
        Budget $budget,
    ): array {
        $registeredObservers = [];
        foreach ($observers as $observer) {
            $registeredObservers[$observer->name()] = true;
        }

        $globalExpected = [];
        $globalValid = [];
        $orphanControls = [];
        foreach ($expectedBrokenControls as $ctrl) {
            $globalExpected[$this->key($ctrl['category'], $ctrl['target'], $ctrl['observer'] ?? null)] = $ctrl;
            if (isset($ctrl['observer']) && !isset($registeredObservers[$ctrl['observer']])) {
                $orphanControls[] = $ctrl + ['kind' => 'expected_broken'];
            }
        }
        foreach ($validControls as $ctrl) {
            $globalValid[$this->key($ctrl['category'], $ctrl['target'], $ctrl['observer'] ?? null)] = $ctrl;
            if (isset($ctrl['observer']) && !isset($registeredObservers[$ctrl['observer']])) {
                $orphanControls[] = $ctrl + ['kind' => 'valid'];
            }
        }

        $results = [];
        $calibratedCount = 0;
        $uncalibratedCount = 0;
        $failedCount = 0;

        foreach ($observers as $observer) {
            $observerName = $observer->name();
            $expectedMap = [];
            foreach ($expectedBrokenControls as $ctrl) {
                if (isset($ctrl['observer']) && $ctrl['observer'] !== $observerName) {
                    continue;
                }
                $expectedMap[$this->key($ctrl['category'], $ctrl['target'])] = $ctrl;
            }
            $validMap = [];
            foreach ($validControls as $ctrl) {
                if (isset($ctrl['observer']) && $ctrl['observer'] !== $observerName) {
                    continue;
                }
                $validMap[$this->key($ctrl['category'], $ctrl['target'])] = $ctrl;
            }

            $assessment = $observer->analyze($model, $budget);
            $foundKeys = [];
            $unexpected = [];

            foreach ($assessment->findings as $finding) {
                $k = $this->key($finding->category, $finding->target);
                $foundKeys[$k] = $finding;
                if (isset($validMap[$k])) {
                    $unexpected[] = $finding->toArray();
                }
            }

            $truePositives = 0;
            $missedDespiteComplete = [];
            $missedWithBlindSpot = [];
            $hasBlindSpotOrIncomplete = Completeness::Complete !== $assessment->completeness || [] !== $assessment->blindSpots;

            foreach ($expectedMap as $k => $ctrl) {
                if (isset($foundKeys[$k])) {
                    ++$truePositives;
                } elseif ($hasBlindSpotOrIncomplete) {
                    $missedWithBlindSpot[] = $ctrl;
                } else {
                    $missedDespiteComplete[] = $ctrl;
                }
            }

            $falseNegatives = count($missedDespiteComplete) + count($missedWithBlindSpot);
            $falsePositives = count($unexpected);
            $hasControls = [] !== $expectedMap || [] !== $validMap;

            if (!$hasControls) {
                $status = self::STATUS_UNCALIBRATED;
                $calibrated = false;
                ++$uncalibratedCount;
            } elseif (0 === $falsePositives && 0 === $falseNegatives && Completeness::Complete === $assessment->completeness) {
                $status = self::STATUS_CALIBRATED;
                $calibrated = true;
                ++$calibratedCount;
            } else {
                $status = self::STATUS_FAILED;
                $calibrated = false;
                ++$failedCount;
            }

            $results[$observerName] = [
                'observer' => $observerName,
                'status' => $status,
                'completeness' => $assessment->completeness->value,
                'expected_controls_count' => count($expectedMap),
                'valid_controls_count' => count($validMap),
                'true_positives' => $truePositives,
                'false_negatives' => $falseNegatives,
                'false_positives' => $falsePositives,
                'missed_despite_complete' => $missedDespiteComplete,
                'missed_with_blind_spot' => $missedWithBlindSpot,
                'unexpected_findings' => $unexpected,
                'blind_spots' => array_map(static fn (BlindSpot $b): array => $b->toArray(), $assessment->blindSpots),
                'calibrated' => $calibrated,
            ];
        }

        if ([] !== $orphanControls) {
            $overallStatus = self::STATUS_FAILED;
        } elseif ([] === $results || (0 === $calibratedCount && 0 === $failedCount)) {
            $overallStatus = self::STATUS_UNCALIBRATED;
        } elseif (0 === $failedCount && 0 === $uncalibratedCount) {
            $overallStatus = self::STATUS_CALIBRATED;
        } else {
            $overallStatus = self::STATUS_FAILED;
        }

        return [
            'status' => $overallStatus,
            'calibrated' => self::STATUS_CALIBRATED === $overallStatus,
            'budget' => $budget->toArray(),
            'expected_controls_count' => count($globalExpected),
            'valid_controls_count' => count($globalValid),
            'orphan_controls' => $orphanControls,
            'results' => $results,
        ];
    }

    /**
     * Evaluate all five production observers against independent, in-memory known-broken
     * and known-valid control fixtures so calibration proves genuine detection capability
     * and false-positive silence without mutating any project files.
     *
     * @return array<string, mixed>
     */
    public function evaluateStandardSuite(bool $workerMode = false, ?Budget $budget = null): array
    {
        $budget ??= new Budget(maxSteps: 500);
        $model = $this->buildStandardCalibrationModel();

        $observers = [
            new PlaneDriftObserver(),
            new WiringIntegrityObserver(),
            new SecurityObserver(),
            new WorkerSafetyObserver($workerMode),
            new CoverageStrengthObserver(),
        ];

        $expectedBrokenControls = [
            ['observer' => 'plane_drift', 'category' => 'plane_drift', 'target' => 'route:cal_old_checkout'],
            ['observer' => 'plane_drift', 'category' => 'plane_drift', 'target' => 'route:cal_new_checkout'],
            ['observer' => 'wiring_integrity', 'category' => 'broken_reference', 'target' => 'template:cal/broken_nav.html.twig'],
            ['observer' => 'security', 'category' => 'unprotected_mutating_route', 'target' => 'route:cal_unprotected_pay'],
            ['observer' => 'worker_safety', 'category' => 'stateful_service_mutation', 'target' => 'symbol:App\\Calibration\\LeakyCache'],
            ['observer' => 'coverage_strength', 'category' => 'weak_test_coverage', 'target' => 'symbol:App\\Calibration\\ShallowService'],
        ];

        $validControls = [
            ['observer' => 'plane_drift', 'category' => 'plane_drift', 'target' => 'route:cal_stable_home'],
            ['observer' => 'wiring_integrity', 'category' => 'broken_reference', 'target' => 'template:cal/valid_nav.html.twig'],
            ['observer' => 'security', 'category' => 'unprotected_mutating_route', 'target' => 'route:cal_protected_admin'],
            ['observer' => 'worker_safety', 'category' => 'stateful_service_mutation', 'target' => 'symbol:App\\Calibration\\CleanService'],
            ['observer' => 'coverage_strength', 'category' => 'weak_test_coverage', 'target' => 'symbol:App\\Calibration\\TestedService'],
        ];

        return $this->evaluate($model, $observers, $expectedBrokenControls, $validControls, $budget);
    }

    private function buildStandardCalibrationModel(): WorkspaceModel
    {
        $nullStore = new class implements FileStore {
            public function root(): string { return '/virtual-calibration'; }
            public function exists(string $relativePath): bool { return false; }
            public function isFile(string $relativePath): bool { return false; }
            public function isLink(string $relativePath): bool { return false; }
            public function read(string $relativePath): string { throw new \RuntimeException('In-memory calibration store.'); }
            public function sha256(string $relativePath): string { throw new \RuntimeException('In-memory calibration store.'); }
            public function mode(string $relativePath): ?int { return null; }
            public function writeAtomic(string $relativePath, string $content, ?int $mode = null): void { throw new \RuntimeException('In-memory calibration store.'); }
            public function rename(string $fromRelative, string $toRelative): void { throw new \RuntimeException('In-memory calibration store.'); }
            public function remove(string $relativePath): void { throw new \RuntimeException('In-memory calibration store.'); }
            public function mkdir(string $relativePath): void { throw new \RuntimeException('In-memory calibration store.'); }
            public function listFiles(array $directories, string $suffix): array { return []; }
        };

        $source = new class implements FactSource {
            public function name(): string
            {
                return 'calibration_fixture_source';
            }

            public function plane(): Plane
            {
                return Plane::Disk;
            }

            public function observe(WorkspaceContext $context): Observation
            {
                $diskNodes = [
                    // Plane drift controls: cal_old_checkout lives in the buffered file; cal_stable_home lives elsewhere.
                    'route:cal_old_checkout' => [
                        'id' => 'route:cal_old_checkout',
                        'kind' => 'route',
                        'name' => 'cal_old_checkout',
                        'methods' => ['GET'],
                        'file' => 'src/Controller/CalibrationBufferedController.php',
                    ],
                    'route:cal_stable_home' => [
                        'id' => 'route:cal_stable_home',
                        'kind' => 'route',
                        'name' => 'cal_stable_home',
                        'methods' => ['GET'],
                        'file' => 'src/Controller/CalibrationStableController.php',
                    ],
                    // Security controls: firewall + one unprotected POST route + one protected POST route.
                    'firewall:main' => [
                        'id' => 'firewall:main',
                        'kind' => 'firewall',
                        'name' => 'main',
                    ],
                    'route:cal_unprotected_pay' => [
                        'id' => 'route:cal_unprotected_pay',
                        'kind' => 'route',
                        'name' => 'cal_unprotected_pay',
                        'path' => '/pay',
                        'methods' => ['POST'],
                        'file' => 'src/Controller/CalibrationPayController.php',
                    ],
                    'route:cal_protected_admin' => [
                        'id' => 'route:cal_protected_admin',
                        'kind' => 'route',
                        'name' => 'cal_protected_admin',
                        'path' => '/admin/update',
                        'methods' => ['POST'],
                        'access_control_roles' => ['ROLE_ADMIN'],
                        'file' => 'src/Controller/CalibrationAdminController.php',
                    ],
                    // Wiring integrity controls: one template with missing route, one with valid route.
                    'template:cal/broken_nav.html.twig' => [
                        'id' => 'template:cal/broken_nav.html.twig',
                        'kind' => 'template',
                        'name' => 'cal/broken_nav.html.twig',
                    ],
                    'template:cal/valid_nav.html.twig' => [
                        'id' => 'template:cal/valid_nav.html.twig',
                        'kind' => 'template',
                        'name' => 'cal/valid_nav.html.twig',
                    ],
                    // Worker safety controls: one mutable non-readonly service, one clean readonly service.
                    'symbol:App\\Calibration\\LeakyCache' => [
                        'id' => 'symbol:App\\Calibration\\LeakyCache',
                        'kind' => 'symbol',
                        'name' => 'App\\Calibration\\LeakyCache',
                        'readonly' => false,
                        'file' => 'src/Calibration/LeakyCache.php',
                        'mutated_properties' => ['items' => [['method' => 'store', 'line' => 14]]],
                    ],
                    'symbol:App\\Calibration\\CleanService' => [
                        'id' => 'symbol:App\\Calibration\\CleanService',
                        'kind' => 'symbol',
                        'name' => 'App\\Calibration\\CleanService',
                        'readonly' => true,
                        'file' => 'src/Calibration/CleanService.php',
                    ],
                    // Coverage strength controls: one mentions_only target, one exercised target.
                    'symbol:App\\Calibration\\ShallowService' => [
                        'id' => 'symbol:App\\Calibration\\ShallowService',
                        'kind' => 'symbol',
                        'name' => 'App\\Calibration\\ShallowService',
                    ],
                    'symbol:App\\Calibration\\TestedService' => [
                        'id' => 'symbol:App\\Calibration\\TestedService',
                        'kind' => 'symbol',
                        'name' => 'App\\Calibration\\TestedService',
                    ],
                    'test:App\\Tests\\ShallowServiceTest' => [
                        'id' => 'test:App\\Tests\\ShallowServiceTest',
                        'kind' => 'test',
                        'name' => 'App\\Tests\\ShallowServiceTest',
                    ],
                    'test:App\\Tests\\TestedServiceTest' => [
                        'id' => 'test:App\\Tests\\TestedServiceTest',
                        'kind' => 'test',
                        'name' => 'App\\Tests\\TestedServiceTest',
                    ],
                ];

                $bufferNodes = [
                    'route:cal_new_checkout' => [
                        'id' => 'route:cal_new_checkout',
                        'kind' => 'route',
                        'name' => 'cal_new_checkout',
                        'methods' => ['GET'],
                        'file' => 'src/Controller/CalibrationBufferedController.php',
                    ],
                ];

                $facts = [
                    new Fact('template:cal/broken_nav.html.twig', 'references_route', 'route:cal_missing_route', Plane::Disk, Certainty::Proven, $this->name(), ['file' => 'templates/cal/broken_nav.html.twig', 'line' => 2]),
                    new Fact('template:cal/valid_nav.html.twig', 'references_route', 'route:cal_stable_home', Plane::Disk, Certainty::Proven, $this->name(), ['file' => 'templates/cal/valid_nav.html.twig', 'line' => 2]),
                    new Fact('test:App\\Tests\\ShallowServiceTest', 'tests_target', 'symbol:App\\Calibration\\ShallowService', Plane::Disk, Certainty::Inferred, $this->name(), ['file' => 'tests/ShallowServiceTest.php', 'strength' => 'mentions_only']),
                    new Fact('test:App\\Tests\\TestedServiceTest', 'tests_target', 'symbol:App\\Calibration\\TestedService', Plane::Disk, Certainty::Proven, $this->name(), ['file' => 'tests/TestedServiceTest.php', 'strength' => 'exercises']),
                ];

                return new Observation(
                    source: $this->name(),
                    plane: Plane::Disk,
                    completeness: Completeness::Complete,
                    freshnessToken: 'standard-calibration-v1',
                    nodes: $diskNodes,
                    facts: $facts,
                    meta: [
                        'plane_nodes' => [Plane::Buffer->value => $bufferNodes],
                    ],
                );
            }
        };

        $context = new WorkspaceContext(
            root: '/virtual-calibration',
            stateDir: '.symple',
            fileStore: $nullStore,
            budget: new Budget(maxSteps: 100),
            buffers: ['src/Controller/CalibrationBufferedController.php' => "<?php\n"],
        );

        return WorkspaceModel::compose($context, [$source]);
    }

    private function key(string $category, string $target, ?string $observer = null): string
    {
        $base = strtolower(trim($category)).'|'.trim($target);

        return null === $observer ? $base : strtolower(trim($observer)).'|'.$base;
    }
}
