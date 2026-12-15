<?php

declare(strict_types=1);

use Minspec\Symple\Console\Application;
use Minspec\Symple\Tools\ConfigurationGuide;
use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Filesystem\Filesystem;

$arguments = array_slice($argv, 1);
$usage = <<<'HELP'
    Usage: php tools/generate-command-guide.php [--check]

    Generate the README installation commands, CLI reference in OPERATIONS.md and
    Composer configuration guide in docs/CONFIGURATION.md. With --check, report
    stale guides and exit with status 1 without writing files.
    HELP;
if (['--help'] === $arguments || ['-h'] === $arguments) {
    fwrite(STDOUT, $usage."\n");
    exit(0);
}
if ([] !== $arguments && ['--check'] !== $arguments) {
    fwrite(STDERR, $usage."\n");
    exit(2);
}

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
require __DIR__.'/ConfigurationGuide.php';

$file = $root.'/OPERATIONS.md';
$filesystem = new Filesystem();
$guide = $filesystem->readFile($file);
$begin = '<!-- BEGIN SYMPLE COMMAND REFERENCE -->';
$end = '<!-- END SYMPLE COMMAND REFERENCE -->';
$start = strpos($guide, $begin);
$stop = strpos($guide, $end);
if (1 !== substr_count($guide, $begin) || 1 !== substr_count($guide, $end) || $start >= $stop) {
    fwrite(STDERR, "OPERATIONS.md must have one ordered pair of command reference markers.\n");
    exit(1);
}

$application = new Application();
$commands = array_diff_key($application->all(), (new SymfonyApplication())->all());
ksort($commands);
$lines = [];
foreach ($commands as $name => $command) {
    if ($name !== $command->getName() || $command->isHidden()) {
        continue;
    }
    $lines[] = '### `'.$name.'`';
    $lines[] = '';
    $lines[] = $command->getDescription();
    $lines[] = '';
    $definition = $command->getDefinition();
    foreach ([...array_values($definition->getArguments()), ...array_values($definition->getOptions())] as $input) {
        $syntax = (new InputDefinition([$input]))->getSynopsis();
        $lines[] = '- `'.$syntax.'` — '.$input->getDescription();
    }
    $lines[] = '';
}

$offset = $start + strlen($begin);
$updated = substr_replace($guide, "\n\n".implode("\n", $lines)."\n", $offset, $stop - $offset);
$configurationFile = $root.'/docs/CONFIGURATION.md';
$configuration = ConfigurationGuide::render(
    $application->find('setup')->getNativeDefinition(),
    $root.'/bin/symple-mago',
    json_decode($filesystem->readFile($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR),
);
$readmeFile = $root.'/README.md';
$readme = $filesystem->readFile($readmeFile);
$site = json_decode($filesystem->readFile($root.'/website/site.json'), true, flags: JSON_THROW_ON_ERROR);
$command = $site['install']['command'];
$steps = str_replace(' && ', " &&\n", $command);
$install = preg_replace_callback(
    '~<!-- BEGIN SYMPLE INSTALL -->.*?<!-- END SYMPLE INSTALL -->~s',
    static fn (): string => "<!-- BEGIN SYMPLE INSTALL -->\n\n```sh\n$steps\n```\n\n<!-- END SYMPLE INSTALL -->",
    $readme,
    count: $count,
);
if (1 !== $count || '' === trim($command)) {
    fwrite(STDERR, "Expected one README install block and a website installation command.\n");
    exit(1);
}

$targets = [
    'README installation commands' => [$readmeFile, $install],
    'CLI command reference' => [$file, $updated],
    'Composer configuration guide' => [$configurationFile, $configuration],
];
$status = 0;
foreach ($targets as $name => [$target, $expected]) {
    if (is_file($target) && $filesystem->readFile($target) === $expected) {
        continue;
    }
    if (['--check'] === $arguments) {
        fwrite(STDERR, "Stale $name. Run php tools/generate-command-guide.php.\n");
        $status = 1;
    } else {
        $filesystem->dumpFile($target, $expected);
    }
}
exit($status);
