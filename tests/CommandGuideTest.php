<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\Console\Application;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class CommandGuideTest extends TestCase
{
    private string $directory;
    private string $source;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/symple-guide-'.bin2hex(random_bytes(8));
        $this->source = $this->directory.'/source';
        mkdir($this->source, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testTheCommandGuideRejectsDriftAndRestoresTheInstalledCommandDefinition(): void
    {
        $script = $this->copyGuideGenerator();
        $guide = $this->source.'/OPERATIONS.md';
        $current = file_get_contents($guide);
        self::assertIsString($current);
        $command = (new Application())->find('setup');
        $description = $command->getDefinition()->getOption('save-project-trust')->getDescription();
        self::assertStringContainsString('### `setup`', $current);
        self::assertStringContainsString($description, $current);
        $stale = str_replace($description, 'Stale option description.', $current);
        file_put_contents($guide, $stale);

        $check = new Process([PHP_BINARY, $script, '--check']);
        self::assertSame(1, $check->run(), $check->getErrorOutput());
        self::assertSame($stale, file_get_contents($guide));
        (new Process([PHP_BINARY, $script]))->mustRun();
        self::assertSame($current, file_get_contents($guide));
        self::assertSame(0, $check->run(), $check->getErrorOutput());
    }

    public function testTheConfigurationGuideTracksShippedProviderDefaultsIndependentlyOfEnvironmentOverrides(): void
    {
        $script = $this->copyGuideGenerator();
        $configuration = $this->source.'/docs/CONFIGURATION.md';
        $guide = $this->source.'/OPERATIONS.md';
        $current = file_get_contents($guide);
        self::assertIsString($current);
        $launcher = $this->source.'/bin/symple-mago';
        $defaultImage = static fn (string $provider): string => trim((new Process(
            ['sh', $launcher, 'image', $provider],
            env: ['SYMPLE_MAGO_IMAGE' => false],
        ))->mustRun()->getOutput());
        $cli = $defaultImage('cli');
        $serena = $defaultImage('serena');
        $original = file_get_contents($configuration);
        self::assertIsString($original);
        self::assertStringContainsString('| Mago CLI | `'.$cli.'` |', $original);
        self::assertStringContainsString('| Serena | `'.$serena.'` |', $original);
        $source = file_get_contents($launcher);
        self::assertIsString($source);
        $changed = str_replace($cli, 'fixture/mago-cli:next', $source, $replacements);
        self::assertSame(1, $replacements);
        file_put_contents($launcher, $changed);

        $env = ['SYMPLE_MAGO_IMAGE' => 'custom/image:override'];
        $check = new Process([PHP_BINARY, $script, '--check'], env: $env);
        self::assertSame(1, $check->run(), $check->getErrorOutput());
        self::assertStringContainsString('Stale Composer configuration guide', $check->getErrorOutput());
        self::assertSame($original, file_get_contents($configuration));
        self::assertSame($current, file_get_contents($guide));

        (new Process([PHP_BINARY, $script], env: $env))->mustRun();
        self::assertSame(str_replace($cli, 'fixture/mago-cli:next', $original), file_get_contents($configuration));
        self::assertSame($current, file_get_contents($guide));
        self::assertSame(0, $check->run(), $check->getErrorOutput());
    }

    public function testTheConfigurationGuideTracksReleaseRequirementsAndBinaries(): void
    {
        $script = $this->copyGuideGenerator();
        $guide = $this->source.'/docs/CONFIGURATION.md';
        $original = file_get_contents($guide);
        self::assertIsString($original);
        $file = $this->source.'/composer.json';
        $source = file_get_contents($file);
        self::assertIsString($source);
        $manifest = json_decode($source, true, flags: JSON_THROW_ON_ERROR);
        unset($manifest['require']['symfony/debug-pack']);
        $manifest['require']['symfony/console'] = '^9.2 || ^10.0';
        $manifest['bin'][] = 'bin/symple-fixture';
        file_put_contents($file, json_encode($manifest, JSON_THROW_ON_ERROR));

        $check = new Process([PHP_BINARY, $script, '--check']);
        self::assertSame(1, $check->run(), $check->getErrorOutput());
        self::assertSame($original, file_get_contents($guide));
        (new Process([PHP_BINARY, $script]))->mustRun();
        $updated = file_get_contents($guide);
        self::assertIsString($updated);
        self::assertStringContainsString('| `symfony/console` | `^9.2 \|\| ^10.0` |', $updated);
        self::assertStringContainsString('`symple-fixture`', $updated);
        self::assertStringNotContainsString('| `symfony/debug-pack` |', $updated);
        self::assertSame(0, $check->run(), $check->getErrorOutput());
    }

    public function testSetupOnlyAppliesConfigurationWhenComposerSuppliesAllPlannedDependencies(): void
    {
        $script = $this->copyGuideGenerator();
        $consumer = $this->directory.'/consumer';
        $requests = $this->setupRequestsInEmptyApplication($consumer);
        $file = $this->source.'/composer.json';
        $source = file_get_contents($file);
        self::assertIsString($source);
        $manifest = json_decode($source, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], array_diff_key($requests, $manifest['require']), 'Composer supplies all development packages identified by the public setup plan.');
        (new Process([PHP_BINARY, $script]))->mustRun();
        self::assertSame(['.', '..', 'composer.json'], scandir($consumer));
        self::assertSame("{}\n", file_get_contents($consumer.'/composer.json'));

        $guide = file_get_contents($this->source.'/docs/CONFIGURATION.md');
        self::assertIsString($guide);
        $manualHeading = "## Manual development setup\n";
        $start = strpos($guide, $manualHeading);
        self::assertNotFalse($start);
        $afterHeading = substr($guide, $start + strlen($manualHeading));
        $nextHeading = strpos($afterHeading, "\n## ");
        $manualSection = false === $nextHeading ? $afterHeading : substr($afterHeading, 0, $nextHeading);
        foreach (explode("\n", $manualSection) as $line) {
            self::assertFalse(str_starts_with($line, '|'), 'Composer supplies every requested package.');
        }
        self::assertStringContainsString('`vendor/bin/symple setup --apply`', $manualSection);
        self::assertStringNotContainsString($consumer, $guide);

        $documentedOptions = [];
        foreach (explode("\n", $guide) as $line) {
            if (!str_starts_with($line, '| `--')) {
                continue;
            }
            $endTick = strpos($line, '` |', 5);
            if (false !== $endTick) {
                $documentedOptions[] = substr($line, 5, $endTick - 5);
            }
        }
        $setup = (new Application())->find('setup')->getNativeDefinition();
        self::assertEqualsCanonicalizing(array_keys($setup->getOptions()), $documentedOptions, 'Only command-local options have documented setup defaults.');
    }

    public function testInstallGuidesShowTheOptOutBeforeTheFirstInstallCommand(): void
    {
        $root = dirname(__DIR__);
        $readme = file_get_contents($root.'/README.md');
        $site = file_get_contents($root.'/website/site.json');
        $configuration = file_get_contents($root.'/docs/CONFIGURATION.md');
        self::assertIsString($readme);
        self::assertIsString($site);
        self::assertIsString($configuration);
        $optOut = 'composer config --json extra.symple.auto-setup false';
        self::assertStringContainsString('composer require ', $readme);
        self::assertStringContainsString($optOut, explode('composer require ', $readme, 2)[0]);
        self::assertStringContainsString($optOut, json_decode($site, true, flags: JSON_THROW_ON_ERROR)['install']['intro']);
        self::assertStringContainsString($optOut, $configuration);
        self::assertStringContainsString('| `auto-setup` | `true` |', $configuration);
    }

    public function testShippedSkillsHaveValidFrontmatterAndNoEscapingRelativeLinks(): void
    {
        foreach (['symple-setup', 'symple-build', 'symple-verify'] as $name) {
            $content = file_get_contents(dirname(__DIR__).'/skills/'.$name.'/SKILL.md');
            self::assertIsString($content);
            self::assertStringStartsWith("---\nname: ".$name."\n", $content);
            self::assertStringNotContainsString('](../', $content);
        }
    }

    /** @return array<string, string> Package names and constraints from the consumer-facing plan. */
    private function setupRequestsInEmptyApplication(string $root): array
    {
        mkdir($root);
        file_put_contents($root.'/composer.json', "{}\n");
        $command = new CommandTester((new Application())->find('setup'));
        self::assertSame(0, $command->execute(['--project-root' => $root, '--format' => 'json']), $command->getDisplay());
        $data = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertSame('plan', $data['mode']);

        $requested = array_filter($data['dependencies'], static fn (array $row): bool => $row['install_requested']);

        return array_column($requested, 'constraint', 'package');
    }

    public function testReadmeUsesTheWebsiteInstallSequence(): void
    {
        $script = $this->copyGuideGenerator();
        $readme = $this->source.'/README.md';
        $site = $this->source.'/website/site.json';
        $config = json_decode(file_get_contents($site), true, flags: JSON_THROW_ON_ERROR);
        $config['install']['command'] = 'composer require example/runtime && composer require --dev example/tool';
        file_put_contents($site, json_encode($config, JSON_THROW_ON_ERROR));

        $check = new Process([PHP_BINARY, $script, '--check']);
        self::assertSame(1, $check->run());
        self::assertStringContainsString('README installation commands', $check->getErrorOutput());
        (new Process([PHP_BINARY, $script]))->mustRun();
        self::assertStringContainsString("composer require example/runtime &&\ncomposer require --dev example/tool", file_get_contents($readme));
        self::assertSame(0, $check->run(), $check->getErrorOutput());
    }

    private function copyGuideGenerator(): string
    {
        $root = dirname(__DIR__);
        mkdir($this->source.'/tools', 0777, true);
        mkdir($this->source.'/bin');
        mkdir($this->source.'/docs');
        mkdir($this->source.'/website');
        foreach ([
            'tools/generate-command-guide.php', 'tools/ConfigurationGuide.php', 'bin/symple-mago', 'composer.json',
            'OPERATIONS.md', 'docs/CONFIGURATION.md', 'website/site.json', 'README.md',
        ] as $file) {
            copy($root.'/'.$file, $this->source.'/'.$file);
        }
        symlink($root.'/vendor', $this->source.'/vendor');

        return $this->source.'/tools/generate-command-guide.php';
    }
}
