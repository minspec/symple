<?php

declare(strict_types=1);

use Minspec\Symple\Mate\Capabilities;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->import('symple.php');
    $container->services()->set(Capabilities::class)->autowire()->public()->arg('$projectRoot', '%mate.root_dir%');
};
