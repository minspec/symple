<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\Console\Application;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

final class CommandGuideTest extends TestCase
{
    private TempWorkspace $workspace;
    private string $source;

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('symple-guide', 'source');
        $this->source = $this->workspace->root;
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public function testGuideGeneratorDetectsDriftAndRestoresOperationsConfigAndReadme(): void
    {
        $script = $this->copyGuideGenerator();
        $guide = $this->source.'/OPERATIONS.md';
        $configuration = $this->source.'/docs/CONFIGURATION.md';
        $readme = $this->source.'/README.md';
        $launcher = $this->source.'/bin/symple-mago';
        $site = $this->source.'/website/site.json';

        $origGuide = (string) file_get_contents($guide);
        $origConfig = (string) file_get_contents($configuration);

        // 1. OPERATIONS.md drift check & restore.
        $description = (new Application())->find('setup')->getDefinition()->getOption('save-project-trust')->getDescription();
        self::assertStringContainsString('### `setup`', $origGuide);
        self::assertStringContainsString($description, $origGuide);
        $staleGuide = str_replace($description, 'Stale option description.', $origGuide);
        file_put_contents($guide, $staleGuide);
        self::assertSame(1, (new Process([PHP_BINARY, $script, '--check']))->run());
        self::assertSame($staleGuide, file_get_contents($guide));
        (new Process([PHP_BINARY, $script]))->mustRun();
        self::assertSame($origGuide, file_get_contents($guide));

        // 2. CONFIGURATION.md tracks shipped provider defaults independently of SYMPLE_MAGO_IMAGE.
        $cli = trim((new Process(['sh', $launcher, 'image', 'cli'], env: ['SYMPLE_MAGO_IMAGE' => false]))->mustRun()->getOutput());
        $serena = trim((new Process(['sh', $launcher, 'image', 'serena'], env: ['SYMPLE_MAGO_IMAGE' => false]))->mustRun()->getOutput());
        self::assertStringContainsString('| Mago CLI | `'.$cli.'` |', $origConfig);
        self::assertStringContainsString('| Serena | `'.$serena.'` |', $origConfig);
        $changedLauncher = str_replace($cli, 'fixture/mago-cli:next', (string) file_get_contents($launcher), $replacements);
        self::assertSame(1, $replacements);
        file_put_contents($launcher, $changedLauncher);
        $env = ['SYMPLE_MAGO_IMAGE' => 'custom/image:override'];
        self::assertSame(1, (new Process([PHP_BINARY, $script, '--check'], env: $env))->run());
        (new Process([PHP_BINARY, $script], env: $env))->mustRun();
        self::assertSame(str_replace($cli, 'fixture/mago-cli:next', $origConfig), file_get_contents($configuration));

        // 3. CONFIGURATION.md tracks composer.json requirements & binaries; README tracks website/site.json.
        $manifest = json_decode((string) file_get_contents($this->source.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        unset($manifest['require']['symfony/debug-pack']);
        $manifest['require']['symfony/console'] = '^9.2 || ^10.0';
        $manifest['bin'][] = 'bin/symple-fixture';
        file_put_contents($this->source.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));

        $siteData = json_decode((string) file_get_contents($site), true, flags: JSON_THROW_ON_ERROR);
        $siteData['install']['command'] = 'composer require example/runtime && composer require --dev example/tool';
        file_put_contents($site, json_encode($siteData, JSON_THROW_ON_ERROR));

        $check = new Process([PHP_BINARY, $script, '--check'], env: $env);
        self::assertSame(1, $check->run());
        self::assertStringContainsString('README installation commands', $check->getErrorOutput());
        (new Process([PHP_BINARY, $script], env: $env))->mustRun();
        $updatedConfig = (string) file_get_contents($configuration);
        self::assertStringContainsString('| `symfony/console` | `^9.2 \|\| ^10.0` |', $updatedConfig);
        self::assertStringContainsString('`symple-fixture`', $updatedConfig);
        self::assertStringNotContainsString('| `symfony/debug-pack` |', $updatedConfig);
        self::assertStringContainsString("composer require example/runtime &&\ncomposer require --dev example/tool", (string) file_get_contents($readme));
        self::assertSame(0, (new Process([PHP_BINARY, $script, '--check'], env: $env))->run());
    }

    public function testGuidesDocumentSetupOptionsOptOutAndShippedSkillsCleanly(): void
    {
        $root = dirname(__DIR__);
        $configuration = (string) file_get_contents($root.'/docs/CONFIGURATION.md');
        $readme = (string) file_get_contents($root.'/README.md');
        $site = json_decode((string) file_get_contents($root.'/website/site.json'), true, flags: JSON_THROW_ON_ERROR);

        // 1. Setup options documented in CONFIGURATION.md match live setup command definition.
        $documentedOptions = [];
        foreach (explode("\n", $configuration) as $line) {
            if (str_starts_with($line, '| `--') && false !== ($endTick = strpos($line, '` |', 5))) {
                $documentedOptions[] = substr($line, 5, $endTick - 5);
            }
        }
        $setup = (new Application())->find('setup')->getNativeDefinition();
        self::assertEqualsCanonicalizing(array_keys($setup->getOptions()), $documentedOptions);

        // 2. Empty consumer setup plan only requests packages supplied by package composer.json.
        $consumer = $this->workspace->base.'/consumer';
        mkdir($consumer);
        file_put_contents($consumer.'/composer.json', "{}\n");
        $tester = new CommandTester((new Application())->find('setup'));
        self::assertSame(0, $tester->execute(['--project-root' => $consumer, '--format' => 'json']));
        $data = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['data'];
        $requested = array_column(array_filter($data['dependencies'], static fn (array $r): bool => $r['install_requested']), 'constraint', 'package');
        $manifest = json_decode((string) file_get_contents($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], array_diff_key($requested, $manifest['require']));

        // 3. Opt-out documented before first composer require in README, site.json, and CONFIGURATION.md.
        $optOut = 'composer config --json extra.symple.auto-setup false';
        self::assertStringContainsString($optOut, explode('composer require ', $readme, 2)[0]);
        self::assertStringContainsString($optOut, $site['install']['intro']);
        self::assertStringContainsString($optOut, $configuration);
        self::assertStringContainsString('| `auto-setup` | `true` |', $configuration);

        // 4. Every shipped skill directory under skills/ has valid frontmatter and no escaping relative links.
        $skillFiles = glob($root.'/skills/*/SKILL.md') ?: [];
        self::assertNotEmpty($skillFiles);
        foreach ($skillFiles as $file) {
            $name = basename(dirname($file));
            $content = (string) file_get_contents($file);
            self::assertStringStartsWith("---\nname: ".$name."\n", $content, $file);
            self::assertStringNotContainsString('](../', $content, $file);
        }
    }

    private function copyGuideGenerator(): string
    {
        $root = dirname(__DIR__);
        foreach (['tools', 'bin', 'docs', 'website'] as $dir) {
            mkdir($this->source.'/'.$dir, 0777, true);
        }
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
