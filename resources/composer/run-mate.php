<?php

declare(strict_types=1);

use Minspec\Symple\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;

// Composer supplies the actual project autoloader. No project bin-dir proxy is executed by this hook.
require $argv[1];
exit((new Application())->run(new ArgvInput(['symple', 'mate', ...array_slice($argv, 2)])));
