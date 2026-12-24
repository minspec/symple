<?php

declare(strict_types=1);

use Minspec\Symple\ApplicationIntelligence;
use Minspec\Symple\AstQuery;
use Minspec\Symple\BrowserDiagnostics;
use Minspec\Symple\RefactorOperation;
use Minspec\Symple\DocsIndex;
use Minspec\Symple\EnvironmentSetup;
use Minspec\Symple\EnvironmentStatus;
use Minspec\Symple\EvolutionLedger;
use Minspec\Symple\Mate\Capabilities;
use Minspec\Symple\NativeTools;
use Minspec\Symple\Operations;
use Minspec\Symple\ProjectInspector;
use Minspec\Symple\ServiceResolver;
use Minspec\Symple\SymfonyGraph;
use Minspec\Symple\SymfonyPreparation;
use Minspec\Symple\WorkspaceFactory;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    foreach ([ProjectInspector::class, NativeTools::class, BrowserDiagnostics::class, SymfonyPreparation::class, ServiceResolver::class, DocsIndex::class, AstQuery::class, SymfonyGraph::class, EvolutionLedger::class, ApplicationIntelligence::class, WorkspaceFactory::class, RefactorOperation::class, EnvironmentSetup::class, EnvironmentStatus::class, Operations::class] as $class) {
        $services->set($class)->autowire();
    }
    $services->set(Capabilities::class)->autowire()->public()->arg('$projectRoot', '%mate.root_dir%');
};
