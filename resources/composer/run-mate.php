<?php

declare(strict_types=1);

use Symfony\Component\Console\Input\ArgvInput;
use Xormania\SymfonyDev\Console\Application;

// Composer supplies the actual project autoloader. No project bin-dir proxy is executed by this hook.
require $argv[1];
exit((new Application())->run(new ArgvInput(['symfony-dev', 'mate', ...array_slice($argv, 2)])));
