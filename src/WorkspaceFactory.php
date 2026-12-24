<?php

declare(strict_types=1);

namespace Minspec\Symple;

use Composer\InstalledVersions;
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
use Minspec\Symple\Contract\AdapterRegistry;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Observer;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Contract\WorkspaceExtension;
use Minspec\Symple\Engine\Workspace;
use Psr\Container\ContainerInterface;

/** A new set of adapters and one shared budget per operation, including in long-lived hosts. */
final readonly class WorkspaceFactory
{
    public function __construct(
        private DocsIndex $docs = new DocsIndex(),
        private ?BrowserDiagnostics $browser = null,
        private ?ContainerInterface $extensions = null,
    ) {
    }

    public function configuration(string $root): Config
    {
        $files = new ApplicationFiles(new ProjectInspector());

        return Config::fromComposer($files->json($files->path($root, 'composer.json')));
    }

    /** @param array<string, string> $buffers */
    public function open(
        string $root,
        Config $config,
        array $buffers = [],
        bool $workerMode = false,
        bool $trustProjectCode = false,
    ): Workspace {
        if ([] !== $config->extensions && !$trustProjectCode) {
            throw new \InvalidArgumentException('Configured workspace extensions require --trust-project-code. No extension was loaded.');
        }
        if ([] !== $config->extensions && realpath(InstalledVersions::getRootPackage()['install_path'] ?? '') !== $root) {
            throw new \InvalidArgumentException("Run workspace extensions from the selected project's own Composer installation.");
        }
        $context = new WorkspaceContext(
            $root, $config->stateDir, new LocalFileSystemStore($root), new Budget(maxSteps: 10_000), $buffers, $trustProjectCode,
        );
        $registry = new AdapterRegistry([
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
        foreach ($config->extensions as $class) {
            $registry->extend($this->extension($class), $context);
        }
        foreach ($config->disabledAdapters as $id) {
            $registry->disable($id);
        }

        return new Workspace($context, $registry);
    }

    /** @param class-string $class */
    private function extension(string $class): WorkspaceExtension
    {
        if (!is_subclass_of($class, WorkspaceExtension::class) || WorkspaceExtension::API !== $class::apiVersion()) {
            throw new \InvalidArgumentException("Missing or incompatible workspace extension $class. Expected API ".WorkspaceExtension::API.'.');
        }
        if (!$this->extensions?->has($class)) {
            return new $class();
        }

        $extension = $this->extensions->get($class);
        if (!$extension instanceof WorkspaceExtension || WorkspaceExtension::API !== $extension::apiVersion()) {
            throw new \InvalidArgumentException("Invalid workspace extension service for $class.");
        }

        return $extension;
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
