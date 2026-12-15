<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use Minspec\Symple\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;

// Register classes on demand. The full project autoloader also runs every autoload.files entry.
$vendor = $argv[1];
$composer = $vendor.'/composer';
require $composer.'/ClassLoader.php';
$loader = new ClassLoader($vendor);
$loader->addClassMap(require $composer.'/autoload_classmap.php');
foreach (require $composer.'/autoload_psr4.php' as $prefix => $paths) {
    $loader->setPsr4($prefix, $paths);
}
foreach (require $composer.'/autoload_namespaces.php' as $prefix => $paths) {
    $loader->set($prefix, $paths);
}
$loader->register();

// PHP cannot autoload functions. Only bootstrap the Symfony helpers used by Console and DI.
foreach ([
    'symfony/deprecation-contracts' => 'function.php',
    'symfony/polyfill-mbstring' => 'bootstrap.php',
    'symfony/polyfill-ctype' => 'bootstrap.php',
    'symfony/polyfill-deepclone' => 'bootstrap.php',
    'symfony/polyfill-php85' => 'bootstrap.php',
    'symfony/polyfill-intl-grapheme' => 'bootstrap.php',
    'symfony/polyfill-intl-normalizer' => 'bootstrap.php',
    'symfony/string' => 'Resources/functions.php',
] as $package => $file) {
    if (InstalledVersions::isInstalled($package) && null !== $path = InstalledVersions::getInstallPath($package)) {
        require $path.'/'.$file;
    }
}

exit((new Application())->run(new ArgvInput(['symple', 'mate', ...array_slice($argv, 2)])));
