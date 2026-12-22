<?php

declare(strict_types=1);

use Minspec\Symple\Console\Application;
use Minspec\Symple\Tools\ConfigurationGuide;
use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Input\InputDefinition;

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

$readFile = static function (string $path): string {
    $contents = file_get_contents($path);
    if (false === $contents) {
        throw new RuntimeException('Unable to read file: '.$path);
    }

    return $contents;
};

$writeAtomic = static function (string $path, string $contents): void {
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new RuntimeException('Unable to create directory: '.$dir);
    }
    $tmp = $dir.'/.tmp-'.bin2hex(random_bytes(8));
    if (false === file_put_contents($tmp, $contents)) {
        throw new RuntimeException('Unable to write temporary file: '.$tmp);
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Unable to replace file: '.$path);
    }
};

$file = $root.'/OPERATIONS.md';
$guide = $readFile($file);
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
    json_decode($readFile($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR),
);
$readmeFile = $root.'/README.md';
$readme = $readFile($readmeFile);
$site = json_decode($readFile($root.'/website/site.json'), true, flags: JSON_THROW_ON_ERROR);
$command = $site['install']['command'];
$steps = str_replace(' && ', " &&\n", $command);
$installBegin = '<!-- BEGIN SYMPLE INSTALL -->';
$installEnd = '<!-- END SYMPLE INSTALL -->';
$installStart = strpos($readme, $installBegin);
$installStop = strpos($readme, $installEnd);
if (1 !== substr_count($readme, $installBegin)
    || 1 !== substr_count($readme, $installEnd)
    || false === $installStart
    || false === $installStop
    || $installStart >= $installStop
    || '' === trim($command)) {
    fwrite(STDERR, "Expected one README install block and a website installation command.\n");
    exit(1);
}
$install = substr_replace(
    $readme,
    "\n\n```sh\n$steps\n```\n\n",
    $installStart + strlen($installBegin),
    $installStop - ($installStart + strlen($installBegin)),
);

$targets = [
    'README installation commands' => [$readmeFile, $install],
    'CLI command reference' => [$file, $updated],
    'Composer configuration guide' => [$configurationFile, $configuration],
];
$status = 0;
foreach ($targets as $name => [$target, $expected]) {
    if (is_file($target) && $readFile($target) === $expected) {
        continue;
    }
    if (['--check'] === $arguments) {
        fwrite(STDERR, "Stale $name. Run php tools/generate-command-guide.php.\n");
        $status = 1;
    } else {
        $writeAtomic($target, $expected);
    }
}
exit($status);
