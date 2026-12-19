<?php

declare(strict_types=1);

namespace Minspec\Symple\Console;

use Minspec\Symple\Operations;
use Symfony\Component\Console\Application as BaseApplication;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class Application extends BaseApplication
{
    public function __construct(?Operations $operations = null)
    {
        parent::__construct('symple');
        $this->addCommand(new MateCommand());
        $operations ??= Operations::create();
        foreach (['inspect', 'setup', 'detach', 'environment', 'prepare', 'resolve-service', 'graph', 'docs', 'ast', 'intel', 'refactor', 'tools', 'browser-diagnostics'] as $name) {
            $this->addCommand(new OperationCommand($operations, $name));
        }
    }

    public function doRun(InputInterface $input, OutputInterface $output): int
    {
        if ($input instanceof ArgvInput && 'mate' === $input->getFirstArgument()) {
            return $this->get('mate')->run($input, $output);
        }
        $json = 'json' === $input->getParameterOption('--format', 'text');
        if ($json) {
            $input->setInteractive(false);
        }
        try {
            return parent::doRun($input, $output);
        } catch (\Throwable $e) {
            if (!$json) {
                throw $e;
            }
            $output->writeln(json_encode([
                'operation' => $input->getFirstArgument(),
                'status' => 'failed',
                'summary' => $e->getMessage(),
                'error' => ['type' => 'invalid_input'],
                'changes' => [],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return 1;
        }
    }
}
