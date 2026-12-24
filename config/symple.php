<?php

declare(strict_types=1);

use Minspec\Symple\ApplicationIntelligence;
use Minspec\Symple\AstQuery;
use Minspec\Symple\BrowserDiagnostics;
use Minspec\Symple\DocsIndex;
use Minspec\Symple\EnvironmentSetup;
use Minspec\Symple\EnvironmentStatus;
use Minspec\Symple\EvolutionLedger;
use Minspec\Symple\NativeTools;
use Minspec\Symple\Operations;
use Minspec\Symple\ProjectInspector;
use Minspec\Symple\RefactorOperation;
use Minspec\Symple\ServiceResolver;
use Minspec\Symple\SymfonyGraph;
use Minspec\Symple\SymfonyPreparation;
use Minspec\Symple\WorkspaceFactory;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_locator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    foreach ([
        ProjectInspector::class, NativeTools::class, BrowserDiagnostics::class, SymfonyPreparation::class,
        ServiceResolver::class, DocsIndex::class, AstQuery::class, SymfonyGraph::class, EvolutionLedger::class,
        ApplicationIntelligence::class, RefactorOperation::class, EnvironmentSetup::class,
        EnvironmentStatus::class, Operations::class,
    ] as $class) {
        $services->set($class)->autowire();
    }
    $services->set(WorkspaceFactory::class)->autowire()
        ->arg('$extensions', tagged_locator('symple.workspace_extension', 'id'));
};
