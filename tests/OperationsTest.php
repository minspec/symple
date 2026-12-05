<?php

declare(strict_types=1);

namespace Xormania\SymfonyDev\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Xormania\SymfonyDev\Console\Application;
use Xormania\SymfonyDev\Mate\Capabilities;
use Xormania\SymfonyDev\Operations;

final class OperationsTest extends TestCase
{
    private string $directory;
    private Operations $operations;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/sf-dev-ops-'.bin2hex(random_bytes(8));
        mkdir($this->directory.'/app', 0777, true);
        file_put_contents($this->directory.'/app/composer.json', json_encode([
            'require' => ['php' => '^8.4', 'symfony/framework-bundle' => '^8.0'],
            'require-dev' => ['symfony/maker-bundle' => '^1.68'],
            'extra' => ['symfony-dev' => ['browser-output' => 'var/custom/browser-diagnostics.json']],
        ], JSON_THROW_ON_ERROR));
        $this->operations = Operations::create();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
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

        $mate = new Capabilities($this->operations, $root);
        self::assertSame('incomplete', ResponseEncoder::decode($mate->tools())['untrusted_data']['status']);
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

        $mate = new Capabilities($this->operations, $root);
        self::assertSame($result, ResponseEncoder::decode($mate->browserDiagnostics($path))['untrusted_data']);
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

        $mate = new Capabilities($this->operations, $root);
        self::assertSame($result, ResponseEncoder::decode($mate->browserDiagnostics())['untrusted_data']);
    }

    public function testStandaloneBrowserVisitReportsHttpAndNavigationFailuresWithoutAProfile(): void
    {
        $root = $this->directory.'/app';
        $path = 'browser-diagnostics.json';
        $base = ['version' => 1, 'responses' => [], 'requestFailures' => [], 'pageErrors' => []];
        $mate = new Capabilities($this->operations, $root);
        foreach ([[503, null, 'HTTP 503'], [200, 'Selector timed out', 'visit error'], [null, 'Connection refused', 'visit error']] as [$status, $error, $summary]) {
            $visit = ['url' => 'http://127.0.0.1/orders', 'status' => $status, 'error' => $error];
            file_put_contents($root.'/'.$path, json_encode($base + ['visit' => $visit + ['headers' => ['ignored']]], JSON_THROW_ON_ERROR));
            $result = $this->operations->run('browser-diagnostics', ['project_root' => $root, 'path' => $path]);
            self::assertSame('completed', $result['status']);
            self::assertStringContainsString($summary, $result['summary']);
            self::assertSame($visit, $result['data']['visit']);
            self::assertSame($result, ResponseEncoder::decode($mate->browserDiagnostics($path))['untrusted_data']);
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
}
