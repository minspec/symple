<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
use Minspec\Symple\Tests\Support\SurfaceDriver;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;

final class ServiceResolverTest extends TestCase
{
    private TempWorkspace $workspace;
    private SurfaceDriver $driver;

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('symple-resolver');
        $this->driver = new SurfaceDriver($this->workspace->root);
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public function testResolveServiceFailsClosedWhenUnpreparedWithoutLoadingAutoloader(): void
    {
        $this->writePreparedProject(publishArtifacts: false);
        $this->workspace->write('vendor/autoload.php', '<?php file_put_contents(__DIR__."/autoload-canary", "loaded");');

        $result = $this->driver->run('resolve-service', ['query' => 'App\\Contract']);
        self::assertSame('incomplete', $result['status']);
        self::assertFalse($result['data']['complete']);
        self::assertFalse($result['data']['found']);
        self::assertNull($result['data']['preparation_generation']);

        $this->driver->assertCliMateParity('resolve-service', ['query' => 'App\\Contract'], 'resolveService', ['App\\Contract'], expectedExitCode: 2);
        self::assertFileDoesNotExist($this->workspace->path('vendor/autoload-canary'));
    }

    public function testResolveServiceResolvesAliasChainsDependenciesTagsAndConsumersAcrossCliAndMate(): void
    {
        $this->writePreparedProject();

        $cli = $this->driver->assertCliMateParity('resolve-service', ['query' => '\\App\\LegacyContract'], 'resolveService', ['\\App\\LegacyContract'], expectedExitCode: 0)['cli'];
        $data = $cli['data'];
        self::assertTrue($data['found']);
        self::assertTrue($data['complete']);
        self::assertSame(64, strlen((string) $data['preparation_generation']));
        self::assertTrue(ctype_xdigit($data['preparation_generation']) && strtolower($data['preparation_generation']) === $data['preparation_generation']);
        self::assertSame('App\\LocalGateway', $data['service_id']);
        self::assertSame('App\\LocalGateway', $data['resolved_class']);
        self::assertSame(['App\\LegacyContract', 'App\\Contract', 'App\\LocalGateway'], $data['alias_chain']);
        self::assertSame([[
            'position' => 0,
            'service_id' => 'app.clock',
            'resolved_service_id' => 'app.clock',
            'resolved_class' => 'App\\SystemClock',
        ]], $data['dependencies']);
        self::assertSame(['kernel.event_listener' => [['event' => 'kernel.request', 'method' => 'onRequest']]], $data['tags']);
        self::assertSame([[
            'service_id' => 'App\\Consumer',
            'class' => 'App\\Consumer',
            'position' => 0,
            'injected_id' => 'App\\Contract',
        ]], $data['consumers']);
    }

    public function testResolveServiceSupportsConcreteClassLookupAmbiguousClassesAndEmptyTagsObject(): void
    {
        $this->writePreparedProject(stateDir: '.tooling/sf');

        $byClass = $this->driver->run('resolve-service', ['query' => 'App\\SystemClock']);
        self::assertSame('app.clock', $byClass['data']['service_id']);
        self::assertStringContainsString('"tags":{}', json_encode($byClass, JSON_THROW_ON_ERROR));

        $ambiguous = $this->driver->run('resolve-service', ['query' => 'App\\SharedWorker']);
        self::assertFalse($ambiguous['data']['found']);
        self::assertSame(['app.worker.a', 'app.worker.b'], $ambiguous['data']['matches']);

        $missing = $this->driver->run('resolve-service', ['query' => 'App\\DoesNotExist']);
        self::assertFalse($missing['data']['found']);
        self::assertSame([], $missing['data']['matches']);

        // byte-kitsune/mago-symfony-wiring emits schema_version '2' when no framework hook tags exist.
        (new PreparedWorkspaceFixture($this->workspace->root, '.tooling/sf'))->publishPrepared(
            container: [
                'schema_version' => '2',
                'definitions' => ['App\\TaglessService' => ['class' => 'App\\TaglessService', 'arguments' => []]],
                'aliases' => ['App\\TaglessContract' => 'App\\TaglessService'],
                'source_sha256' => str_repeat('a', 64),
            ],
            publishGraph: false,
            preparationId: str_repeat('c', 32),
        );
        $v2 = $this->driver->run('resolve-service', ['query' => 'App\\TaglessContract']);
        self::assertSame('completed', $v2['status']);
        self::assertSame('App\\TaglessService', $v2['data']['resolved_class']);
    }

    public function testResolveServiceFailsClosedOnStalePreparationAndInvalidQuery(): void
    {
        $this->writePreparedProject();
        $this->workspace->write('src/Consumer.php', "<?php namespace App; final class Consumer { /* changed */ }\n");

        $stale = $this->driver->run('resolve-service', ['query' => 'App\\Contract']);
        self::assertSame('incomplete', $stale['status']);
        self::assertFalse($stale['data']['complete']);
        self::assertNull($stale['data']['resolved_class']);

        [$code, $invalid] = $this->driver->cli('resolve-service', ['query' => '   ']);
        self::assertSame(1, $code);
        self::assertSame('invalid_input', $invalid['error']['type'] ?? null);
    }

    private function writePreparedProject(string $stateDir = '.symple', bool $publishArtifacts = true): void
    {
        $fixture = (new PreparedWorkspaceFixture($this->workspace->root, $stateDir))
            ->writeBaseSkeleton('fixture/consumer')
            ->writeFiles([
                'src/Consumer.php' => "<?php namespace App; final class Consumer {}\n",
                'config/services.yaml' => "services: {}\n",
            ]);
        if (!$publishArtifacts) {
            return;
        }
        $fixture->publishPrepared(
            container: [
                'definitions' => [
                    'App\\Consumer' => ['class' => 'App\\Consumer', 'arguments' => ['App\\Contract'], 'tags' => []],
                    'App\\LocalGateway' => ['class' => 'App\\LocalGateway', 'arguments' => ['app.clock'], 'tags' => ['kernel.event_listener' => [['event' => 'kernel.request', 'method' => 'onRequest']]]],
                    'app.clock' => ['class' => 'App\\SystemClock', 'arguments' => [], 'tags' => []],
                    'app.worker.a' => ['class' => 'App\\SharedWorker', 'arguments' => [], 'tags' => []],
                    'app.worker.b' => ['class' => 'App\\SharedWorker', 'arguments' => [], 'tags' => []],
                ],
                'aliases' => ['App\\Contract' => 'App\\LocalGateway', 'App\\LegacyContract' => 'App\\Contract'],
                'source_sha256' => str_repeat('a', 64),
            ],
            publishGraph: false,
            preparationId: str_repeat('b', 32),
            preparedAt: '2026-01-01T00:00:00+00:00',
        );
    }
}
