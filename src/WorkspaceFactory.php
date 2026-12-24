<?php

declare(strict_types=1);

namespace Minspec\Symple;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\Adapter\Observer\CoverageStrengthObserver;
use Minspec\Symple\Adapter\Observer\PlaneDriftObserver;
use Minspec\Symple\Adapter\Observer\SecurityObserver;
use Minspec\Symple\Adapter\Observer\WiringIntegrityObserver;
use Minspec\Symple\Adapter\Observer\WorkerSafetyObserver;
use Minspec\Symple\Adapter\Planner\CrossLayerEditPlanner;
use Minspec\Symple\Adapter\Source\AssetsAndTranslationsFactSource;
use Minspec\Symple\Adapter\Source\CompiledContainerFactSource;
use Minspec\Symple\Adapter\Source\MarkdownDocsFactSource;
use Minspec\Symple\Adapter\Source\PhpAstFactSource;
use Minspec\Symple\Adapter\Source\RuntimeBrowserFactSource;
use Minspec\Symple\Adapter\Source\TwigFactSource;
use Minspec\Symple\Adapter\Source\YamlConfigFactSource;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Observer;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Engine\Workspace;

/** A new set of adapters and one shared budget per operation, including in long-lived hosts. */
final readonly class WorkspaceFactory
{
    public function __construct(
        private DocsIndex $docs = new DocsIndex(),
        private ?BrowserDiagnostics $browser = null,
    ) {
    }

    /** @param array<string, string> $buffers */
    public function open(string $root, string $stateDir, array $buffers = [], bool $workerMode = false): Workspace
    {
        $context = new WorkspaceContext(
            $root, $stateDir, new LocalFileSystemStore($root), new Budget(maxSteps: 10_000), $buffers,
        );

        return new Workspace($context, [
            new CompiledContainerFactSource(),
            new PhpAstFactSource(),
            new TwigFactSource(),
            new YamlConfigFactSource(),
            new AssetsAndTranslationsFactSource(),
            new MarkdownDocsFactSource($this->docs),
            new RuntimeBrowserFactSource($this->browser),
            ...self::observers($workerMode),
            new CrossLayerEditPlanner(new CrossLayerRefactor(docsIndex: $this->docs)),
        ]);
    }

    /** @return list<Observer> */
    public static function observers(bool $workerMode): array
    {
        return [
            new PlaneDriftObserver(),
            new WiringIntegrityObserver(),
            new SecurityObserver(),
            new WorkerSafetyObserver($workerMode),
            new CoverageStrengthObserver(),
        ];
    }
}
