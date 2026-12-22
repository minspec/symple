<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\Console\Application;
use Minspec\Symple\Operations;
use Minspec\Symple\Tests\Support\SurfaceDriver;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;

final class OperationsTest extends TestCase
{
    private TempWorkspace $workspace;
    private string $directory;
    private Operations $operations;
    private SurfaceDriver $driver;

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('sf-dev-ops');
        $this->directory = $this->workspace->base;
        $this->workspace->writeJson('composer.json', [
            'require' => ['php' => '>=8.6.1', 'symfony/framework-bundle' => '8.3.*@dev'],
            'require-dev' => ['symfony/maker-bundle' => '^1.68'],
            'extra' => ['symple' => ['browser-output' => 'var/custom/browser-diagnostics.json']],
        ]);
        $this->driver = new SurfaceDriver($this->workspace->root);
        $this->operations = $this->driver->operations;
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public function testShellCompletionDistinguishesDirectoriesFromFilePaths(): void
    {
        $app = new Application($this->operations);
        foreach ([
            ['inspect', '--project-root=', 'directories'],
            ['setup', '--host-project-root=', 'directories'],
            ['setup', '--mcp-file=', 'paths'],
            ['ast', '--path=', 'paths'],
            ['docs', '--path=', 'paths'],
            ['browser-diagnostics', 'var/', 'paths'],
            ['docs', '--heading=', null],
        ] as [$name, $token, $expected]) {
            $command = $app->get($name);
            $input = CompletionInput::fromTokens([$name, $token], 1);
            $input->bind($command->getDefinition());
            $command->complete($input, $suggestions = new CompletionSuggestions());
            self::assertSame($expected, $suggestions->getPathSuggestion(), $name.' '.$token);
        }
    }

    public function testInspectionDistinguishesDeclaredInstalledAndLockedFacts(): void
    {
        file_put_contents($this->directory.'/app/composer.lock', json_encode([
            'packages-dev' => [['name' => 'symfony/maker-bundle', 'version' => 'v1.68.1']],
        ], JSON_THROW_ON_ERROR));
        $result = $this->operations->run('inspect', ['project_root' => $this->directory.'/app']);
        self::assertSame('completed', $result['status']);
        self::assertSame('require-dev', $result['data']['packages']['symfony/maker-bundle']['declared_in']);
        self::assertNull($result['data']['packages']['symfony/maker-bundle']['installed_version']);
        self::assertSame('v1.68.1', $result['data']['packages']['symfony/maker-bundle']['locked_version']);
        self::assertFalse($result['data']['installed_metadata_available']);
        self::assertSame('var/custom/browser-diagnostics.json', $result['data']['config']['browser_output']);

        mkdir($this->directory.'/app/vendor/composer', 0777, true);
        file_put_contents($this->directory.'/app/vendor/composer/installed.json', json_encode([
            'packages' => [['name' => 'symfony/maker-bundle', 'version' => 'v1.68.0']],
        ], JSON_THROW_ON_ERROR));
        $result = $this->operations->run('inspect', ['project_root' => $this->directory.'/app']);
        self::assertTrue($result['data']['installed_metadata_available']);
        self::assertSame('v1.68.0', $result['data']['packages']['symfony/maker-bundle']['installed_version']);

        file_put_contents($this->directory.'/app/vendor/composer/installed.json', json_encode([
            ['name' => 'symfony/maker-bundle', 'version' => 'v1.68.0'],
        ], JSON_THROW_ON_ERROR));
        $result = $this->operations->run('inspect', ['project_root' => $this->directory.'/app']);
        self::assertSame('invalid_input', $result['error']['type']);
    }

    public function testInvalidRootAndMalformedProjectAreStructuredCliErrors(): void
    {
        $application = new Application($this->operations);
        $tester = new CommandTester($application->find('inspect'));
        self::assertSame(1, $tester->execute(['--project-root' => $this->directory, '--format' => 'json']));
        $result = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('failed', $result['status']);
        self::assertSame('invalid_input', $result['error']['type']);

        file_put_contents($this->directory.'/app/composer.json', '{broken');
        self::assertSame('failed', $this->operations->run('inspect', ['project_root' => $this->directory.'/app'])['status']);

        $tester = new CommandTester($application->find('tools'));
        self::assertSame(1, $tester->execute(['--project-root' => $this->directory.'/app', '--limit' => 'potato', '--format' => 'json']));
        self::assertSame('invalid_input', json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['error']['type']);

        $application->setAutoExit(false);
        $appTester = new ApplicationTester($application);
        self::assertSame(1, $appTester->run(['command' => 'inspect', '--unknown-option' => true, '--format' => 'json']));
        self::assertSame('failed', json_decode($appTester->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['status']);
    }

    public function testNativeDiscoveryUsesBoundProjectAndRejectsCommandInput(): void
    {
        $root = $this->directory.'/app';
        mkdir($root.'/bin', 0777, true);
        mkdir($root.'/vendor', 0777, true);
        file_put_contents($root.'/vendor/autoload.php', '<?php file_put_contents(__DIR__."/autoload-executed", "yes");');
        file_put_contents($root.'/bin/console', <<<'PHP'
<?php
require __DIR__.'/../vendor/autoload.php';
file_put_contents(__DIR__.'/../entrypoint-executed', 'yes');
if (['list', 'make', '--format=json', '--no-interaction'] !== array_slice($argv, 1)) { exit(9); }
echo json_encode(['commands' => [['name' => 'make:controller', 'description' => getcwd()], ['name' => 'cache:clear']]]);
PHP);
        $blocked = $this->operations->run('tools', ['project_root' => $root]);
        self::assertSame('incomplete', $blocked['status']);
        self::assertFalse($blocked['data']['project_code_executed']);
        self::assertSame('incomplete', $this->operations->run('tools', [
            'project_root' => $root,
            'trust_project_code' => 'false',
        ])['status']);

        self::assertSame('incomplete', $this->driver->mate('tools')['status']);
        self::assertFileDoesNotExist($root.'/entrypoint-executed');
        self::assertFileDoesNotExist($root.'/vendor/autoload-executed');

        $tester = new CommandTester((new Application($this->operations))->find('tools'));
        self::assertSame(0, $tester->execute(['--project-root' => $root, '--trust-project-code' => true, '--format' => 'json']));
        $result = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('completed', $result['status'], json_encode($result));
        self::assertSame('make:controller', $result['data']['items'][0]['name']);
        self::assertSame(realpath($root), $result['data']['items'][0]['description']);
        self::assertSame(1, $result['data']['total']);
        self::assertFileExists($root.'/entrypoint-executed');
        self::assertFileExists($root.'/vendor/autoload-executed');
        self::assertTrue($result['data']['evidence']['trust_project_code']);

        $injected = $this->operations->run('tools', [
            'project_root' => $root,
            'name' => 'make:foo; touch nope',
            'trust_project_code' => true,
        ]);
        self::assertSame('failed', $injected['status']);
        self::assertFileDoesNotExist($root.'/nope');
    }

    public function testNativeDiscoveryReportsMissingAndMalformedMetadataWithoutRawErrors(): void
    {
        $root = $this->directory.'/app';
        $arguments = ['project_root' => $root, 'kind' => 'mate', 'trust_project_code' => true];
        self::assertSame('incomplete', $this->operations->run('tools', $arguments)['status']);
        mkdir($root.'/vendor/bin', 0777, true);
        file_put_contents($root.'/vendor/bin/mate', '<?php echo "not-json"; fwrite(STDERR, "secret-example");');
        $result = $this->operations->run('tools', $arguments);
        self::assertSame('incomplete', $result['status']);
        self::assertStringNotContainsString('secret-example', (string) json_encode($result));
    }

    public function testBrowserDiagnosticsUseSameExactProfileAndFailureEvidenceThroughCliAndMate(): void
    {
        $root = $this->directory.'/app';
        $path = 'results/test/browser-diagnostics.json';
        $request = ['requestId' => 3, 'method' => 'GET', 'url' => 'http://127.0.0.1/orders?page=2', 'turboFrame' => 'orders'];
        mkdir(dirname($root.'/'.$path), 0777, true);
        file_put_contents($root.'/'.$path, json_encode([
            'version' => 1,
            'responses' => [$request + ['token' => 'abc123', 'status' => 200, 'headers' => ['ignored' => 'ignored']]],
            'requestFailures' => [$request + ['error' => 'net::ERR_ABORTED']],
            'pageErrors' => [['name' => 'AbortError', 'message' => 'signal is aborted without reason', 'stack' => null]],
        ], JSON_THROW_ON_ERROR));

        $tester = new CommandTester((new Application($this->operations))->find('browser-diagnostics'));
        self::assertSame(0, $tester->execute(['path' => $path, '--project-root' => $root, '--format' => 'json']));
        $result = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('completed', $result['status']);
        self::assertSame($path, $result['data']['artifact']);
        self::assertSame(3, $result['data']['responses'][0]['requestId']);
        self::assertSame('symfony-profiler://profile/abc123', $result['data']['responses'][0]['profileUri']);
        self::assertArrayNotHasKey('headers', $result['data']['responses'][0]);
        self::assertArrayNotHasKey('dropped', $result['data']);
        self::assertArrayNotHasKey('visit', $result['data']);
        self::assertSame($request + ['error' => 'net::ERR_ABORTED'], $result['data']['requestFailures'][0]);
        self::assertSame('AbortError', $result['data']['pageErrors'][0]['name']);

        self::assertSame($result, $this->driver->mate('browserDiagnostics', [$path]));
    }

    public function testBrowserDiagnosticsUsesConfiguredDefaultPath(): void
    {
        $root = $this->directory.'/app';
        $path = 'var/custom/browser-diagnostics.json';
        mkdir(dirname($root.'/'.$path), 0777, true);
        file_put_contents($root.'/'.$path, json_encode([
            'version' => 1,
            'responses' => [['requestId' => 1, 'method' => 'GET', 'url' => 'http://127.0.0.1/', 'turboFrame' => null, 'token' => 'tok99', 'status' => 200]],
            'requestFailures' => [],
            'pageErrors' => [],
        ], JSON_THROW_ON_ERROR));

        $result = $this->operations->run('browser-diagnostics', ['project_root' => $root]);
        self::assertSame('completed', $result['status']);
        self::assertSame($path, $result['data']['artifact']);
        self::assertSame('symfony-profiler://profile/tok99', $result['data']['responses'][0]['profileUri']);

        self::assertSame($result, $this->driver->mate('browserDiagnostics'));
    }

    public function testStandaloneBrowserVisitReportsHttpAndNavigationFailuresWithoutAProfile(): void
    {
        $root = $this->directory.'/app';
        $path = 'browser-diagnostics.json';
        $base = ['version' => 1, 'responses' => [], 'requestFailures' => [], 'pageErrors' => []];
        foreach ([[503, null, 'HTTP 503'], [200, 'Selector timed out', 'visit error'], [null, 'Connection refused', 'visit error']] as [$status, $error, $summary]) {
            $visit = ['url' => 'http://127.0.0.1/orders', 'status' => $status, 'error' => $error];
            file_put_contents($root.'/'.$path, json_encode($base + ['visit' => $visit + ['headers' => ['ignored']]], JSON_THROW_ON_ERROR));
            $result = $this->operations->run('browser-diagnostics', ['project_root' => $root, 'path' => $path]);
            self::assertSame('completed', $result['status']);
            self::assertStringContainsString($summary, $result['summary']);
            self::assertSame($visit, $result['data']['visit']);
            self::assertSame($result, $this->driver->mate('browserDiagnostics', [$path]));
        }
    }

    public function testBrowserDiagnosticsRejectsEscapingPathsAndNonArtifactFiles(): void
    {
        $root = $this->directory.'/app';
        $outside = $this->directory.'/browser-diagnostics.json';
        file_put_contents($outside, '{"version":1,"responses":[],"requestFailures":[],"pageErrors":[]}');
        symlink($outside, $root.'/browser-diagnostics.json');
        symlink($this->directory, $root.'/linked-directory');

        foreach (['../browser-diagnostics.json', $outside, 'browser-diagnostics.json', 'linked-directory/browser-diagnostics.json', 'composer.json'] as $path) {
            $result = $this->operations->run('browser-diagnostics', ['project_root' => $root, 'path' => $path]);
            self::assertSame('failed', $result['status'], $path);
            self::assertSame('invalid_input', $result['error']['type'], $path);
            self::assertNull($result['data'], $path);
        }
    }

    public function testBrowserDiagnosticsRejectsMalformedAndOversizedArtifacts(): void
    {
        $root = $this->directory.'/app';
        $arguments = ['project_root' => $root, 'path' => 'browser-diagnostics.json'];
        $artifact = $root.'/browser-diagnostics.json';
        foreach ([
            '{"version":2}',
            '{"version":1,"responses":{},"requestFailures":[],"pageErrors":[]}',
            '{"version":1,"responses":[{"requestId":1,"token":"../escape","method":"GET","url":"http://localhost","status":200,"turboFrame":null}],"requestFailures":[],"pageErrors":[]}',
            '{"version":1,"responses":[],"requestFailures":[],"pageErrors":[],"visit":{"url":"http://localhost","status":700,"error":null}}',
            '{"version":1,"responses":[],"requestFailures":[],"pageErrors":[],"visit":{"url":"http://localhost","status":null}}',
            '{"version":1,"responses":[],"requestFailures":[],"pageErrors":[],"dropped":{"responses":0,"requestFailures":0,"pageErrors":-1}}',
        ] as $document) {
            file_put_contents($artifact, $document);
            $result = $this->operations->run('browser-diagnostics', $arguments);
            self::assertSame('failed', $result['status']);
            self::assertSame('invalid_input', $result['error']['type']);
        }

        file_put_contents($artifact, str_repeat(' ', 1024 * 1024 + 1));
        $result = $this->operations->run('browser-diagnostics', $arguments);
        self::assertSame('failed', $result['status']);
        self::assertStringContainsString('exceeds 1 MiB', $result['summary']);
    }

    public function testBrowserLauncherHonorsConfiguredOutputPathAndOverrides(): void
    {
        $root = $this->directory.'/app';
        $stubBin = $this->directory.'/stub-bin';
        mkdir($stubBin, 0777, true);
        // Stub npm + node so the shell launcher runs without starting Chromium.
        file_put_contents($stubBin.'/npm', "#!/bin/sh\nexit 0\n");
        file_put_contents($stubBin.'/node', <<<'SH'
#!/bin/sh
if [ "$1" = "-e" ]; then
    exit 0
fi
printf '{"version":1,"responses":[{"requestId":1,"token":"cap77","method":"GET","url":"%s","status":200,"turboFrame":null}],"requestFailures":[],"pageErrors":[]}\n' "$3"
SH);
        chmod($stubBin.'/npm', 0755);
        chmod($stubBin.'/node', 0755);

        $launcher = dirname(__DIR__).'/bin/symple-browser';
        $symlinkLauncher = $this->directory.'/symple-browser-link';
        symlink($launcher, $symlinkLauncher);

        $runLauncher = static function (array $args, array $extraEnv = []) use ($root, $stubBin): array {
            $env = array_merge($_ENV, [
                'PATH' => $stubBin.PATH_SEPARATOR.(string) getenv('PATH'),
                'PHP_BIN' => PHP_BINARY,
                'SYMPLE_BROWSER_OUTPUT' => '',
            ], $extraEnv);
            $process = new \Symfony\Component\Process\Process($args, $root, $env);
            $process->run();

            return [$process->getExitCode(), trim($process->getOutput()), trim($process->getErrorOutput())];
        };

        // 1. Default capture honors extra.symple.browser-output (var/custom/browser-diagnostics.json) via symlinked launcher.
        [$code, $stdout, $stderr] = $runLauncher([$symlinkLauncher, 'http://127.0.0.1:8765/orders']);
        self::assertSame(0, $code, $stderr);
        self::assertSame('var/custom/browser-diagnostics.json', $stdout);
        self::assertFileExists($root.'/var/custom/browser-diagnostics.json');
        self::assertFileDoesNotExist($root.'/var/symple/browser-diagnostics.json');

        // BrowserDiagnostics::read() with omitted path reads that exact captured artifact.
        $read = $this->operations->run('browser-diagnostics', ['project_root' => $root]);
        self::assertSame('completed', $read['status']);
        self::assertSame('var/custom/browser-diagnostics.json', $read['data']['artifact']);
        self::assertSame('symfony-profiler://profile/cap77', $read['data']['responses'][0]['profileUri']);

        // 2. Environment variable overrides composer.json.
        [$code, $stdout, $stderr] = $runLauncher([$launcher, 'http://127.0.0.1:8765/env'], [
            'SYMPLE_BROWSER_OUTPUT' => 'var/env-override/browser-diagnostics.json',
        ]);
        self::assertSame(0, $code, $stderr);
        self::assertSame('var/env-override/browser-diagnostics.json', $stdout);
        self::assertFileExists($root.'/var/env-override/browser-diagnostics.json');

        // 3. Explicit --output flag overrides both environment variable and composer.json.
        [$code, $stdout, $stderr] = $runLauncher(
            [$launcher, '--output', 'var/flag-override/browser-diagnostics.json', 'http://127.0.0.1:8765/flag'],
            ['SYMPLE_BROWSER_OUTPUT' => 'var/env-override/browser-diagnostics.json'],
        );
        self::assertSame(0, $code, $stderr);
        self::assertSame('var/flag-override/browser-diagnostics.json', $stdout);
        self::assertFileExists($root.'/var/flag-override/browser-diagnostics.json');

        // 4. Invalid configured extra.symple.browser-output fails with exit 2 instead of silently writing elsewhere.
        file_put_contents($root.'/composer.json', json_encode([
            'extra' => ['symple' => ['browser-output' => '../escape/browser-diagnostics.json']],
        ], JSON_THROW_ON_ERROR));
        [$code, , $stderr] = $runLauncher([$launcher, 'http://127.0.0.1:8765/bad']);
        self::assertSame(2, $code);
        self::assertStringContainsString('browser-output', $stderr);
    }
}
