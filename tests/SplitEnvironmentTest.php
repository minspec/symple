<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\Mate\Capabilities;
use Minspec\Symple\Operations;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class SplitEnvironmentTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symple split '.bin2hex(random_bytes(6));
        mkdir($this->root.'/tools/bin', 0777, true);
        file_put_contents($this->root.'/composer.json', json_encode([
            'config' => ['bin-dir' => 'tools/bin'],
            'extra' => ['symple' => ['modules' => ['maker' => false, 'profiler' => false]]],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->root.'/tools/bin/mate', <<<'PHP'
            <?php
            file_put_contents('mate-ran', 'yes');
            echo '{"tools":[{"name":"server-info"}]}';
            PHP);
        $this->executable('tools/bin/symple-mago', <<<'SH'
            echo "$*" >> providers
            case "$3" in
                image) echo "test-image-$4" ;;
                version) echo '1.61.0' ;;
                *) exit 1 ;;
            esac
            SH);
        $this->executable('tools/bin/symple-browser', 'test "$1" = --help');
        // Route Compose exec through the real CLI with an isolated PATH and no Docker service.
        $this->executable('docker', <<<'SH'
            echo "$*" >> docker-ran
            case "$1 $2" in
                'image inspect') test ! -f cold ;;
                'info --format') exit 0 ;;
                'compose ps') test ! -f stopped && echo container ;;
                'compose port') echo '127.0.0.1:8443' ;;
                'compose exec')
                    test "$3" = -T && test "$4" = --workdir && test "$7" = php && test "$8" = ./tools/bin/symple || exit 1
                    if test -f "$8"; then exec "$FIXTURE_PHP" "$8"; fi
                    shift 8
                    exec "$FIXTURE_PHP" "$FIXTURE_CLI" "$@"
                    ;;
                *) exit 1 ;;
            esac
            SH);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    private function executable(string $path, string $body): void
    {
        file_put_contents($this->root.'/'.$path, "#!/bin/sh\n".$body."\n");
        chmod($this->root.'/'.$path, 0755);
    }

    private function inspect(string $runtime = 'symfony-docker', int $exit = 0, array $options = ['--probe', '--trust-project-code']): array
    {
        $cli = dirname(__DIR__).'/bin/symple';
        $process = new Process([PHP_BINARY, $cli, 'environment', '--format=json', '--runtime='.$runtime, ...$options],
            $this->root, ['PATH' => $this->root, 'FIXTURE_PHP' => PHP_BINARY, 'FIXTURE_CLI' => $cli]);
        self::assertSame($exit, $process->run(), $process->getOutput().$process->getErrorOutput());
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $result['data'] ?? $result;
    }

    public function testPreviewAndRejectedProbesNeverExecute(): void
    {
        $preview = $this->inspect(options: []);
        self::assertFalse($preview['project_code_executed']);
        self::assertSame('not_probed', $preview['runtimes']['application']['status']);
        self::assertFalse($this->inspect(exit: 2, options: ['--probe'])['project_code_executed']);
        foreach (['--compose-service=--help', '--application-root=../app'] as $invalid) {
            self::assertSame('invalid_input', $this->inspect(exit: 1, options: ['--probe', '--trust-project-code', $invalid])['error']['type']);
        }
        self::assertFileDoesNotExist($this->root.'/docker-ran');
        self::assertFileDoesNotExist($this->root.'/providers');
        self::assertFileDoesNotExist($this->root.'/mate-ran');
    }

    public function testNativeAndSingleRuntimeProbesUseOnlyTheirOwnEntryPoints(): void
    {
        $host = $this->inspect('host');
        self::assertSame(['mago', 'serena', 'browser'], array_keys($host['probes']));
        self::assertFileDoesNotExist($this->root.'/mate-ran');
        unlink($this->root.'/docker-ran');
        unlink($this->root.'/providers');
        $app = $this->inspect('application');
        self::assertSame(['mate'], array_keys($app['probes']));
        self::assertSame(1, $app['probes']['mate']['count']);
        self::assertFileDoesNotExist($this->root.'/docker-ran');
        self::assertFileDoesNotExist($this->root.'/providers');
        $native = $this->inspect('native');
        self::assertSame(['native', 'native', 'native'], array_column($native['probes'], 'runtime'));
        self::assertStringNotContainsString('image', file_get_contents($this->root.'/providers'));
        $mate = new Capabilities(Operations::create(), $this->root);
        $result = ResponseEncoder::decode($mate->environment(true, true, 'application'))['untrusted_data'];
        self::assertSame($app['probes'], $result['data']['probes']);
    }

    public function testHostComparesTheRecordedBindingWithTheCurrentCheckout(): void
    {
        $setup = Operations::create()->run('setup', [
            'project_root' => $this->root, 'host_project_root' => '/another/checkout', 'apply' => true,
        ]);
        self::assertNotSame('failed', $setup['status']);
        $binding = $this->root.'/.symple/mcp.json';
        $before = file_get_contents($binding);
        self::assertTrue($this->inspect('native', options: [])['capabilities']['serena']['configured']);
        $host = $this->inspect('host');
        self::assertFalse($host['capabilities']['serena']['configured']);
        self::assertStringContainsString('--host-project-root', implode(' ', $host['next_steps']));
        self::assertSame($before, file_get_contents($binding));
    }

    public function testComposeCombinesResultsAndKeepsTheApplicationFailure(): void
    {
        $args = ['--probe', '--trust-project-code', '--compose-service=backend', '--application-root=/srv/my app'];
        $report = $this->inspect(options: $args)['runtimes'];
        self::assertSame(8443, $report['host']['https_port']);
        self::assertSame('host', $report['host']['probes']['browser']['runtime']);
        self::assertSame('application', $report['application']['probes']['mate']['runtime']);
        self::assertSame(['/srv/my app', 'backend'], array_slice($report['application']['argv'], 5, 2));

        file_put_contents($this->root.'/tools/bin/mate', <<<'PHP'
            <?php
            fwrite(STDERR, 'Mate is running under PHP "8.4.27" but this project expects PHP "8.5". Run it as "private invocation".');
            exit(1);
            PHP);
        $report = $this->inspect(exit: 2)['runtimes'];
        self::assertSame('completed', $report['host']['status']);
        $mate = $report['application']['probes']['mate'];
        self::assertSame('php_version_mismatch', $mate['reason']);
        self::assertStringContainsString('8.4.27', $mate['summary']);
        self::assertStringContainsString('8.5', $mate['summary']);
        self::assertStringNotContainsString('private invocation', json_encode($report, JSON_THROW_ON_ERROR));
        file_put_contents($this->root.'/tools/bin/mate', '<?php exit(7);');
        $mate = $this->inspect(exit: 2)['runtimes']['application']['probes']['mate'];
        self::assertSame('command_failed', $mate['reason']);
        self::assertSame(7, $mate['evidence']['exit_code']);
        unlink($this->root.'/tools/bin/mate');
        $mate = $this->inspect(exit: 2)['runtimes']['application']['probes']['mate'];
        self::assertSame('missing_entry_point', $mate['reason']);
        self::assertSame('tools/bin/mate', $mate['entry_point']);
    }

    public function testFailedApplicationStartupKeepsExecutionEvidenceAndPublishedPort(): void
    {
        $this->disableHostTools();
        file_put_contents($this->root.'/tools/bin/symple', <<<'PHP'
            <?php
            file_put_contents('application-ran', 'yes');
            throw new RuntimeException('Startup failed before probing Mate.');
            PHP);
        $report = $this->inspect(exit: 2);
        self::assertFileExists($this->root.'/application-ran');
        self::assertFileDoesNotExist($this->root.'/mate-ran');
        self::assertSame('command_failed', $report['runtimes']['application']['reason']);
        self::assertSame(8443, $report['runtimes']['host']['https_port']);
        self::assertFalse($report['runtimes']['host']['project_code_executed']);
        self::assertTrue($report['project_code_executed']);
        self::assertTrue($report['runtimes']['application']['project_code_executed']);
    }

    public function testNoExecutionWhenAllHostToolsAreDisabledAndComposeCannotLaunchPhp(): void
    {
        $this->disableHostTools();
        touch($this->root.'/stopped');
        $report = $this->inspect(exit: 2);
        self::assertSame('service_unavailable', $report['runtimes']['application']['reason']);
        self::assertFalse($report['runtimes']['application']['project_code_executed']);
        self::assertFalse($report['project_code_executed']);
        self::assertStringNotContainsString('compose exec', file_get_contents($this->root.'/docker-ran'));

        unlink($this->root.'/docker');
        $report = $this->inspect(exit: 2);
        self::assertSame([], $report['runtimes']['host']['probes']);
        self::assertSame('docker_missing', $report['runtimes']['application']['reason']);
        self::assertFalse($report['runtimes']['application']['project_code_executed']);
        self::assertFalse($report['project_code_executed']);
    }

    public function testAnApplicationResponseWithoutExecutionEvidenceIsIncomplete(): void
    {
        $this->disableHostTools();
        file_put_contents($this->root.'/tools/bin/symple', <<<'PHP'
            <?php
            echo '{"operation":"environment","data":{"runtime":"application","status":"completed","probes":{"mate":{"status":"completed"}}}}';
            PHP);
        $report = $this->inspect(exit: 2);
        self::assertSame('invalid_response', $report['runtimes']['application']['reason']);
        self::assertTrue($report['runtimes']['application']['project_code_executed']);
        self::assertTrue($report['project_code_executed']);
    }

    private function disableHostTools(): void
    {
        $path = $this->root.'/composer.json';
        $composer = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $composer['extra']['symple']['modules'] += ['mago' => false, 'serena' => false, 'browser' => false];
        file_put_contents($path, json_encode($composer, JSON_THROW_ON_ERROR));
    }

    public function testMissingServicesImagesAndLaunchersHaveDifferentRecoverySteps(): void
    {
        touch($this->root.'/stopped');
        touch($this->root.'/cold');
        $report = $this->inspect(exit: 2)['runtimes'];
        self::assertSame('service_unavailable', $report['application']['reason']);
        self::assertSame('image_unavailable', $report['host']['probes']['mago']['reason']);
        self::assertStringNotContainsString('version', file_get_contents($this->root.'/providers'));
        self::assertFileDoesNotExist($this->root.'/mate-ran');
        unlink($this->root.'/docker');
        $report = $this->inspect(exit: 2)['runtimes'];
        self::assertSame('docker_missing', $report['application']['reason']);
        self::assertSame('docker_missing', $report['host']['probes']['serena']['reason']);
        chmod($this->root.'/tools/bin/symple-mago', 0644);
        self::assertSame('launcher_unavailable', $this->inspect('host', 2)['probes']['mago']['reason']);
        unlink($this->root.'/tools/bin/symple-mago');
        self::assertSame('missing_entry_point', $this->inspect('host', 2)['probes']['mago']['reason']);
    }
}
