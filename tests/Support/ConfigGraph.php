<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Support;

use Symfony\Component\Yaml\Yaml;

/**
 * Slim, cached YAML configuration graph loader for PHPUnit suites.
 *
 * Uses Symfony's real YAML parser (zero regex) to read shared contracts from
 * `dev/conf/`. Full graph integrity validation lives in Python (`dev/conf_graph.py`).
 */
final class ConfigGraph
{
    /** @var array<string, self> */
    private static array $cache = [];

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param array<string, array<string, mixed>> $payloads
     */
    private function __construct(
        private readonly array $nodes,
        private readonly array $payloads,
    ) {
    }

    public static function load(?string $repoRoot = null): self
    {
        $root = rtrim(realpath($repoRoot ?? dirname(__DIR__, 2)) ?: dirname(__DIR__, 2), '/');
        if (isset(self::$cache[$root])) {
            return self::$cache[$root];
        }

        $indexPath = $root.'/dev/conf/index.yml';
        $raw = Yaml::parseFile($indexPath);
        if (!is_array($raw) || !is_array($raw['nodes'] ?? null)) {
            throw new \RuntimeException('Invalid dev/conf/index.yml structure.');
        }

        $nodes = [];
        $payloads = [];
        foreach ($raw['nodes'] as $entry) {
            if (!is_array($entry) || !is_string($entry['id'] ?? null) || !is_string($entry['path'] ?? null)) {
                throw new \RuntimeException('Malformed node entry in dev/conf/index.yml.');
            }
            $id = $entry['id'];
            $path = $root.'/'.$entry['path'];
            $data = Yaml::parseFile($path);
            if (!is_array($data)) {
                throw new \RuntimeException('Expected YAML mapping in '.$entry['path']);
            }
            $nodes[$id] = $entry;
            $payloads[$id] = $data;
        }

        return self::$cache[$root] = new self($nodes, $payloads);
    }

    /** @return array<string, mixed> */
    public function data(string $nodeId): array
    {
        if (!isset($this->payloads[$nodeId])) {
            throw new \InvalidArgumentException('Unknown configuration node: '.$nodeId);
        }

        return $this->payloads[$nodeId];
    }

    public function ref(string $reference): mixed
    {
        [$nodeId, $keyPath] = array_pad(explode('#', $reference, 2), 2, '');
        $current = $this->data($nodeId);
        if ('' === $keyPath) {
            return $current;
        }
        foreach (explode('.', $keyPath) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                throw new \InvalidArgumentException(sprintf('Reference %s missing segment %s.', $reference, $segment));
            }
            $current = $current[$segment];
        }

        return $current;
    }

    /** @return array<string, array<string, mixed>> */
    public function nodes(): array
    {
        return $this->nodes;
    }
}
