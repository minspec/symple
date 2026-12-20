<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Support\TestKit;

use Minspec\Symple\Console\Application;
use Minspec\Symple\Operations;
use Symfony\Component\Console\Tester\CommandTester;

final class CliSurfaceAdapter implements SurfaceAdapter
{
    public function __construct(
        private readonly Operations $operations,
        private readonly string $projectRoot,
    ) {
    }

    public function name(): string
    {
        return 'cli';
    }

    public function graphNode(string $query, bool $includeDocs = false): array
    {
        $cli = new Application($this->operations);
        $tester = new CommandTester($cli->find('graph'));
        $args = [
            'action' => 'node',
            'query' => $query,
            '--format' => 'json',
            '--project-root' => $this->projectRoot,
        ];
        if (!$includeDocs) {
            $args['--no-docs'] = true;
        }
        $code = $tester->execute($args);
        if (0 !== $code) {
            throw new \RuntimeException('CLI symple graph node failed: '.$tester->getDisplay());
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($tester->getDisplay(), true, 128, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    public function intel(string $action, ?string $query = null, ?string $buffersJson = null): array
    {
        $cli = new Application($this->operations);
        $tester = new CommandTester($cli->find('intel'));
        $args = [
            'action' => $action,
            '--format' => 'json',
            '--project-root' => $this->projectRoot,
        ];
        if (null !== $query) {
            $args['query'] = $query;
        }
        if (null !== $buffersJson) {
            $args['--buffers'] = $buffersJson;
        }
        $code = $tester->execute($args);
        if (0 !== $code) {
            throw new \RuntimeException(sprintf('CLI symple intel %s failed: %s', $action, $tester->getDisplay()));
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($tester->getDisplay(), true, 128, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
