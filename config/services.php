<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Xormania\PhpXor\BrowserDiagnostics;
use Xormania\PhpXor\EnvironmentSetup;
use Xormania\PhpXor\EnvironmentStatus;
use Xormania\PhpXor\Mate\Capabilities;
use Xormania\PhpXor\NativeTools;
use Xormania\PhpXor\Operations;
use Xormania\PhpXor\ProjectInspector;
use Xormania\PhpXor\SymfonyPreparation;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    foreach ([ProjectInspector::class, NativeTools::class, BrowserDiagnostics::class, SymfonyPreparation::class, EnvironmentSetup::class, EnvironmentStatus::class, Operations::class] as $class) {
        $services->set($class)->autowire();
    }
    $services->set(Capabilities::class)->autowire()->public()->arg('$projectRoot', '%mate.root_dir%');
};
