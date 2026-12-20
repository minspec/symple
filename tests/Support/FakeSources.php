<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Support;

use Minspec\Symple\Contract\Assessment;
use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Fact;
use Minspec\Symple\Contract\FactSource;
use Minspec\Symple\Contract\FileStore;
use Minspec\Symple\Contract\Finding;
use Minspec\Symple\Contract\Observation;
use Minspec\Symple\Contract\Observer;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Engine\WorkspaceModel;

/**
 * Reusable pure in-memory fakes for FactSource, Observer, and FileStore ports.
 *
 * Replaces dozens of verbose anonymous classes in contract tests while proving
 * genuine port substitutability with zero disk I/O.
 */
final class FakeSources
{
    public static function nullFileStore(string $root = '/virtual-memory-only'): FileStore
    {
        return new class ($root) implements FileStore {
            public function __construct(private readonly string $root)
            {
            }

            public function root(): string
            {
                return $this->root;
            }

            public function exists(string $relativePath): bool
            {
                return false;
            }

            public function isFile(string $relativePath): bool
            {
                return false;
            }

            public function isLink(string $relativePath): bool
            {
                return false;
            }

            public function read(string $relativePath): string
            {
                throw new \RuntimeException('In-memory test must never read disk: '.$relativePath);
            }

            public function sha256(string $relativePath): string
            {
                throw new \RuntimeException('In-memory test must never hash disk: '.$relativePath);
            }

            public function mode(string $relativePath): ?int
            {
                return null;
            }

            public function writeAtomic(string $relativePath, string $content, ?int $mode = null): void
            {
                throw new \RuntimeException('In-memory test must never write disk.');
            }

            public function rename(string $fromRelative, string $toRelative): void
            {
                throw new \RuntimeException('In-memory test must never rename on disk.');
            }

            public function remove(string $relativePath): void
            {
                throw new \RuntimeException('In-memory test must never remove on disk.');
            }

            public function mkdir(string $relativePath): void
            {
                throw new \RuntimeException('In-memory test must never mkdir on disk.');
            }

            public function listFiles(array $directories, string $suffix): array
            {
                return [];
            }
        };
    }

    /**
     * @param array<string, array<string, mixed>>           $nodes
     * @param list<Fact>                                    $facts
     * @param list<BlindSpot>                               $blindSpots
     * @param (callable(WorkspaceContext): Observation)|null $onObserve
     */
    public static function factSource(
        string $name,
        Plane $plane,
        array $nodes = [],
        array $facts = [],
        Completeness $completeness = Completeness::Complete,
        array $blindSpots = [],
        ?callable $onObserve = null,
        string $freshnessToken = 'fake-tok',
    ): FactSource {
        return new class ($name, $plane, $nodes, $facts, $completeness, $blindSpots, $onObserve, $freshnessToken) implements FactSource {
            /**
             * @param array<string, array<string, mixed>>            $nodes
             * @param list<Fact>                                     $facts
             * @param list<BlindSpot>                                $blindSpots
             * @param (callable(WorkspaceContext): Observation)|null $onObserve
             */
            public function __construct(
                private readonly string $name,
                private readonly Plane $plane,
                private readonly array $nodes,
                private readonly array $facts,
                private readonly Completeness $completeness,
                private readonly array $blindSpots,
                private readonly mixed $onObserve,
                private readonly string $freshnessToken,
            ) {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function plane(): Plane
            {
                return $this->plane;
            }

            public function observe(WorkspaceContext $context): Observation
            {
                if (null !== $this->onObserve) {
                    return ($this->onObserve)($context);
                }

                return new Observation(
                    source: $this->name,
                    plane: $this->plane,
                    completeness: $this->completeness,
                    freshnessToken: $this->freshnessToken,
                    nodes: $this->nodes,
                    facts: $this->facts,
                    blindSpots: $this->blindSpots,
                );
            }
        };
    }

    /**
     * @param list<Finding>                                          $findings
     * @param list<BlindSpot>                                        $blindSpots
     * @param (callable(WorkspaceModel, Budget): Assessment)|null    $onAnalyze
     */
    public static function observer(
        string $name,
        array $findings = [],
        Completeness $completeness = Completeness::Complete,
        array $blindSpots = [],
        int $steps = 0,
        ?callable $onAnalyze = null,
    ): Observer {
        return new class ($name, $findings, $completeness, $blindSpots, $steps, $onAnalyze) implements Observer {
            /**
             * @param list<Finding>                                       $findings
             * @param list<BlindSpot>                                     $blindSpots
             * @param (callable(WorkspaceModel, Budget): Assessment)|null $onAnalyze
             */
            public function __construct(
                private readonly string $name,
                private readonly array $findings,
                private readonly Completeness $completeness,
                private readonly array $blindSpots,
                private readonly int $steps,
                private readonly mixed $onAnalyze,
            ) {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function analyze(WorkspaceModel $model, Budget $budget): Assessment
            {
                if (null !== $this->onAnalyze) {
                    return ($this->onAnalyze)($model, $budget);
                }
                if ($this->steps > 0) {
                    $budget->consume($this->steps);
                }

                return new Assessment($this->name, $this->completeness, $this->findings, $this->blindSpots);
            }
        };
    }

    /** @param array<string, array<string, mixed>> $nodes */
    public static function modelForNodes(array $nodes, Plane $plane = Plane::Compiled, ?FileStore $store = null): WorkspaceModel
    {
        $fileStore = $store ?? self::nullFileStore();

        return WorkspaceModel::compose(
            new WorkspaceContext(
                root: $fileStore->root(),
                stateDir: '.symple',
                fileStore: $fileStore,
                budget: new Budget(maxSteps: 100),
            ),
            [self::factSource('synthetic_'.$plane->value, $plane, nodes: $nodes)],
        );
    }
}
