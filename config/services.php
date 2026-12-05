<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Xormania\SymfonyDev\BrowserDiagnostics;
use Xormania\SymfonyDev\EnvironmentSetup;
use Xormania\SymfonyDev\EnvironmentStatus;
use Xormania\SymfonyDev\Mate\Capabilities;
use Xormania\SymfonyDev\NativeTools;
use Xormania\SymfonyDev\Operations;
use Xormania\SymfonyDev\ProjectInspector;
use Xormania\SymfonyDev\SymfonyPreparation;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    foreach ([ProjectInspector::class, NativeTools::class, BrowserDiagnostics::class, SymfonyPreparation::class, EnvironmentSetup::class, EnvironmentStatus::class, Operations::class] as $class) {
        $services->set($class)->autowire();
    }
    $services->set(Capabilities::class)->autowire()->public()->arg('$projectRoot', '%mate.root_dir%');
};
