<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\Console\Application;
use Minspec\Symple\Mate\Capabilities;
use Minspec\Symple\Operations;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class ServiceResolverTest extends TestCase
{
    private string $directory;
    private string $root;
    private Operations $operations;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/symple-resolver-'.bin2hex(random_bytes(8));
        $this->root = $this->directory.'/app';
        mkdir($this->root, 0777, true);
        $this->operations = Operations::create();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testResolveServiceFailsClosedWhenUnpreparedWithoutLoadingAutoloader(): void
    {
        $this->writePreparedProject(publishArtifacts: false);
        file_put_contents($this->root.'/vendor/autoload.php', '<?php file_put_contents(__DIR__."/autoload-canary", "loaded");');

        $result = $this->operations->run('resolve-service', [
            'project_root' => $this->root,
            'query' => 'App\\Contract',
        ]);
        self::assertSame('incomplete', $result['status']);
        self::assertFalse($result['data']['complete']);
        self::assertFalse($result['data']['found']);
        self::assertNull($result['data']['preparation_generation']);

        $tester = new CommandTester((new Application($this->operations))->find('resolve-service'));
        self::assertSame(2, $tester->execute([
            'query' => 'App\\Contract',
            '--project-root' => $this->root,
            '--format' => 'json',
        ]));
        $cli = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('incomplete', $cli['status']);

        $mate = new Capabilities($this->operations, $this->root);
        $mateResult = ResponseEncoder::decode($mate->resolveService('App\\Contract'))['untrusted_data'];
        self::assertSame('incomplete', $mateResult['status']);
        self::assertFileDoesNotExist($this->root.'/vendor/autoload-canary');
    }

    public function testResolveServiceResolvesAliasChainsDependenciesTagsAndConsumersThroughCliAndMate(): void
    {
        $this->writePreparedProject();

        $tester = new CommandTester((new Application($this->operations))->find('resolve-service'));
        self::assertSame(0, $tester->execute([
            'query' => '\\App\\LegacyContract',
            '--project-root' => $this->root,
            '--format' => 'json',
        ]));
        $cli = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('completed', $cli['status']);
        $data = $cli['data'];
        self::assertTrue($data['found']);
        self::assertTrue($data['complete']);
        self::assertIsString($data['preparation_generation']);
        self::assertSame(64, strlen($data['preparation_generation']));
        self::assertTrue(ctype_xdigit($data['preparation_generation']) && strtolower($data['preparation_generation']) === $data['preparation_generation']);
        self::assertSame('App\\LegacyContract', $data['query']);
        self::assertSame('App\\LocalGateway', $data['service_id']);
        self::assertSame('App\\LocalGateway', $data['resolved_class']);
        self::assertSame(['App\\LegacyContract', 'App\\Contract', 'App\\LocalGateway'], $data['alias_chain']);
        self::assertSame([
            [
                'position' => 0,
                'service_id' => 'app.clock',
                'resolved_service_id' => 'app.clock',
                'resolved_class' => 'App\\SystemClock',
            ],
        ], $data['dependencies']);
        self::assertSame([
            'kernel.event_listener' => [['event' => 'kernel.request', 'method' => 'onRequest']],
        ], $data['tags']);
        self::assertSame([
            [
                'service_id' => 'App\\Consumer',
                'class' => 'App\\Consumer',
                'position' => 0,
                'injected_id' => 'App\\Contract',
            ],
        ], $data['consumers']);

        // Mate tool must return the exact same normalized envelope.
        $mate = new Capabilities($this->operations, $this->root);
        $mateDecoded = ResponseEncoder::decode($mate->resolveService('\\App\\LegacyContract'))['untrusted_data'];
        self::assertSame($cli, $mateDecoded);
    }

    public function testResolveServiceSupportsConcreteClassLookupAmbiguousClassesAndEmptyTagsObject(): void
    {
        $this->writePreparedProject(stateDir: '.tooling/sf');

        // Unique concrete class resolves to its non-FQCN service ID.
        $byClass = $this->operations->run('resolve-service', [
            'project_root' => $this->root,
            'query' => 'App\\SystemClock',
        ]);
        self::assertSame('completed', $byClass['status']);
        self::assertTrue($byClass['data']['found']);
        self::assertSame('app.clock', $byClass['data']['service_id']);
        // Empty tags serializes as JSON object `{}` for parity with Python domain output.
        $encoded = json_encode($byClass, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"tags":{}', $encoded);

        // Multiple services sharing one concrete class return found=false with candidate matches.
        $ambiguous = $this->operations->run('resolve-service', [
            'project_root' => $this->root,
            'query' => 'App\\SharedWorker',
        ]);
        self::assertSame('completed', $ambiguous['status']);
        self::assertFalse($ambiguous['data']['found']);
        self::assertTrue($ambiguous['data']['complete']);
        self::assertSame(['app.worker.a', 'app.worker.b'], $ambiguous['data']['matches']);

        // Missing service returns found=false and complete=true.
        $missing = $this->operations->run('resolve-service', [
            'project_root' => $this->root,
            'query' => 'App\\DoesNotExist',
        ]);
        self::assertSame('completed', $missing['status']);
        self::assertFalse($missing['data']['found']);
        self::assertTrue($missing['data']['complete']);
        self::assertSame([], $missing['data']['matches']);
    }

    public function testResolveServiceFailsClosedOnStalePreparationAndInvalidQuery(): void
    {
        $this->writePreparedProject();
        // Modify tracked application source after preparation -> stale!
        file_put_contents($this->root.'/src/Consumer.php', "<?php namespace App; final class Consumer { /* changed */ }\n");

        $stale = $this->operations->run('resolve-service', [
            'project_root' => $this->root,
            'query' => 'App\\Contract',
        ]);
        self::assertSame('incomplete', $stale['status']);
        self::assertFalse($stale['data']['complete']);
        self::assertNull($stale['data']['resolved_class']);

        // Empty/whitespace query fails as invalid_input.
        $tester = new CommandTester((new Application($this->operations))->find('resolve-service'));
        self::assertSame(1, $tester->execute([
            'query' => '   ',
            '--project-root' => $this->root,
            '--format' => 'json',
        ]));
        $invalid = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('failed', $invalid['status']);
        self::assertSame('invalid_input', $invalid['error']['type']);
    }

    private function writePreparedProject(string $stateDir = '.symple', bool $publishArtifacts = true): void
    {
        $fixture = (new PreparedWorkspaceFixture($this->root, $stateDir))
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
                    'App\\Consumer' => [
                        'class' => 'App\\Consumer',
                        'arguments' => ['App\\Contract'],
                        'tags' => [],
                    ],
                    'App\\LocalGateway' => [
                        'class' => 'App\\LocalGateway',
                        'arguments' => ['app.clock'],
                        'tags' => ['kernel.event_listener' => [['event' => 'kernel.request', 'method' => 'onRequest']]],
                    ],
                    'app.clock' => [
                        'class' => 'App\\SystemClock',
                        'arguments' => [],
                        'tags' => [],
                    ],
                    'app.worker.a' => [
                        'class' => 'App\\SharedWorker',
                        'arguments' => [],
                        'tags' => [],
                    ],
                    'app.worker.b' => [
                        'class' => 'App\\SharedWorker',
                        'arguments' => [],
                        'tags' => [],
                    ],
                ],
                'aliases' => [
                    'App\\Contract' => 'App\\LocalGateway',
                    'App\\LegacyContract' => 'App\\Contract',
                ],
                'source_sha256' => str_repeat('a', 64),
            ],
            publishGraph: false,
            preparationId: str_repeat('b', 32),
            preparedAt: '2026-01-01T00:00:00+00:00',
        );
    }
}
