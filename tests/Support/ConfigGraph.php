<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Support;

use Symfony\Component\Yaml\Yaml;

/**
 * Zero-regex YAML configuration graph loader for dev/conf/ used by PHPUnit tests.
 *
 * Intentionally depends ONLY on Symfony YAML and filesystem paths — never on
 * production analyzers or resolvers — so test expectations stay independent.
 */
final class ConfigGraph
{
    private const CONF_DIR_REL = 'dev/conf';
    private const INDEX_REL = 'dev/conf/index.yml';

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param list<array{source: string, relation: string, target: string}> $edges
     */
    private function __construct(
        private readonly string $repoRoot,
        private readonly array $nodes,
        private readonly array $edges,
    ) {
    }

    public static function load(?string $repoRoot = null): self
    {
        $root = rtrim(realpath($repoRoot ?? dirname(__DIR__, 2)) ?: ($repoRoot ?? dirname(__DIR__, 2)), '/');
        $indexPath = $root.'/'.self::INDEX_REL;
        if (!is_file($indexPath)) {
            throw new \RuntimeException('Configuration graph index missing: '.$indexPath);
        }

        $indexData = Yaml::parseFile($indexPath);
        if (!is_array($indexData) || !is_array($indexData['nodes'] ?? null)) {
            throw new \RuntimeException('Invalid configuration graph index format: '.$indexPath);
        }

        $nodes = [];
        $edges = [];
        foreach ($indexData['nodes'] as $entry) {
            if (!is_array($entry) || !is_string($entry['id'] ?? null)) {
                throw new \RuntimeException('Malformed configuration node entry in '.$indexPath);
            }
            $id = $entry['id'];
            if (isset($nodes[$id])) {
                throw new \RuntimeException('Duplicate configuration node id: '.$id);
            }
            $relPath = (string) ($entry['path'] ?? '');
            $fullPath = $root.'/'.$relPath;
            $payload = [];
            if (is_file($fullPath)) {
                $parsed = Yaml::parseFile($fullPath);
                if (!is_array($parsed)) {
                    throw new \RuntimeException('Configuration node '.$id.' must decode to a YAML mapping.');
                }
                $payload = $parsed;
            }

            $dependsOn = array_values(array_map('strval', (array) ($entry['depends_on'] ?? [])));
            $consumers = array_values(array_map('strval', (array) ($entry['consumers'] ?? [])));
            $enforcedBy = array_values(array_map('strval', (array) ($entry['enforced_by'] ?? [])));
            $ciLanes = array_values(array_map('strval', (array) ($entry['ci_lanes'] ?? [])));
            $tags = array_values(array_map('strval', (array) ($entry['tags'] ?? [])));

            $nodes[$id] = [
                'id' => $id,
                'path' => $relPath,
                'category' => (string) ($entry['category'] ?? ''),
                'title' => (string) ($entry['title'] ?? ''),
                'description' => (string) ($entry['description'] ?? ''),
                'depends_on' => $dependsOn,
                'consumers' => $consumers,
                'enforced_by' => $enforcedBy,
                'ci_lanes' => $ciLanes,
                'tags' => $tags,
                'exported' => (bool) ($entry['exported'] ?? false),
                'data' => $payload,
            ];

            foreach ($dependsOn as $dep) {
                $edges[] = ['source' => $id, 'relation' => 'depends_on', 'target' => $dep];
            }
            foreach ($consumers as $consumer) {
                $edges[] = ['source' => $id, 'relation' => 'consumed_by', 'target' => $consumer];
            }
            foreach ($enforcedBy as $enforcer) {
                $edges[] = ['source' => $id, 'relation' => 'enforced_by', 'target' => $enforcer];
            }
            foreach ($ciLanes as $lane) {
                $edges[] = ['source' => $id, 'relation' => 'gated_by', 'target' => $lane];
            }
        }

        ksort($nodes, SORT_STRING);

        return new self($root, $nodes, $edges);
    }

    /** @return array<string, array<string, mixed>> */
    public function nodes(): array
    {
        return $this->nodes;
    }

    /** @return array<string, mixed> */
    public function node(string $nodeId): array
    {
        if (!isset($this->nodes[$nodeId])) {
            throw new \OutOfBoundsException('Unknown configuration graph node: '.$nodeId);
        }

        return $this->nodes[$nodeId];
    }

    /** @return array<string, mixed> */
    public function data(string $nodeId): array
    {
        /** @var array<string, mixed> $data */
        $data = $this->node($nodeId)['data'];

        return $data;
    }

    public function ref(string $uri): mixed
    {
        if (!str_contains($uri, '#')) {
            return $this->data($uri);
        }
        [$nodeId, $dotPath] = explode('#', $uri, 2);
        $current = $this->data($nodeId);
        foreach (explode('.', $dotPath) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                throw new \OutOfBoundsException(sprintf('Configuration ref %s missing segment %s', $uri, $segment));
            }
            $current = $current[$segment];
        }

        return $current;
    }

    /** @return list<array<string, mixed>> */
    public function byCategory(string $category): array
    {
        $result = [];
        foreach ($this->nodes as $node) {
            if ($node['category'] === $category) {
                $result[] = $node;
            }
        }

        return $result;
    }

    /** @return list<array{source: string, relation: string, target: string}> */
    public function edges(?string $relation = null): array
    {
        if (null === $relation) {
            return $this->edges;
        }

        return array_values(array_filter(
            $this->edges,
            static fn (array $edge): bool => $edge['relation'] === $relation,
        ));
    }

    /** @return list<string> */
    public function validate(): array
    {
        $errors = [];
        $indexedPaths = [];

        $knownLanes = [];
        if (isset($this->nodes['conf.ci.lanes']['data']['lanes']) && is_array($this->nodes['conf.ci.lanes']['data']['lanes'])) {
            $knownLanes = array_keys($this->nodes['conf.ci.lanes']['data']['lanes']);
        }

        foreach ($this->nodes as $id => $node) {
            $path = (string) $node['path'];
            if (!str_starts_with($path, self::CONF_DIR_REL.'/') || !str_ends_with($path, '.yml')) {
                $errors[] = sprintf('Node %s path must live under %s/<category>/*.yml: %s', $id, self::CONF_DIR_REL, $path);
            }
            if (isset($indexedPaths[$path])) {
                $errors[] = 'Duplicate configuration path registered in index: '.$path;
            }
            $indexedPaths[$path] = true;
            if (false !== $node['exported']) {
                $errors[] = sprintf('Node %s must declare exported: false', $id);
            }
            $expectedPrefix = self::CONF_DIR_REL.'/'.$node['category'].'/';
            if (!str_starts_with($path, $expectedPrefix)) {
                $errors[] = sprintf('Node %s category %s does not match path %s', $id, $node['category'], $path);
            }
            if (!is_file($this->repoRoot.'/'.$path)) {
                $errors[] = sprintf('Node %s file does not exist: %s', $id, $path);
            }
            foreach ($node['depends_on'] as $dep) {
                if (!isset($this->nodes[$dep])) {
                    $errors[] = sprintf('Node %s depends_on unknown node %s', $id, $dep);
                }
            }
            foreach ($node['consumers'] as $consumer) {
                if (!is_file($this->repoRoot.'/'.$consumer)) {
                    $errors[] = sprintf('Node %s consumer does not exist: %s', $id, $consumer);
                }
            }
            foreach ($node['enforced_by'] as $enforcer) {
                if (!is_file($this->repoRoot.'/'.$enforcer)) {
                    $errors[] = sprintf('Node %s enforcing test does not exist: %s', $id, $enforcer);
                }
            }
            if ([] !== $knownLanes) {
                foreach ($node['ci_lanes'] as $lane) {
                    if (!in_array($lane, $knownLanes, true)) {
                        $errors[] = sprintf('Node %s references unknown CI lane: %s', $id, $lane);
                    }
                }
            }
        }

        // Check every YAML file under dev/conf/ is indexed.
        $confDir = $this->repoRoot.'/'.self::CONF_DIR_REL;
        if (is_dir($confDir)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($confDir, \FilesystemIterator::SKIP_DOTS));
            /** @var \SplFileInfo $file */
            foreach ($iterator as $file) {
                if (!$file->isFile() || 'yml' !== $file->getExtension()) {
                    continue;
                }
                $rel = ltrim(substr($file->getPathname(), strlen($this->repoRoot)), '/');
                if (self::INDEX_REL === $rel) {
                    continue;
                }
                if (!isset($indexedPaths[$rel])) {
                    $errors[] = 'Unindexed configuration file on disk: '.$rel;
                }
            }
        }

        // Acyclicity check (Kahn's algorithm).
        $inDegree = array_fill_keys(array_keys($this->nodes), 0);
        $adjacency = array_fill_keys(array_keys($this->nodes), []);
        foreach ($this->nodes as $id => $node) {
            foreach ($node['depends_on'] as $dep) {
                if (isset($this->nodes[$dep])) {
                    $adjacency[$dep][] = $id;
                    ++$inDegree[$id];
                }
            }
        }
        $queue = [];
        foreach ($inDegree as $id => $deg) {
            if (0 === $deg) {
                $queue[] = $id;
            }
        }
        $visited = 0;
        while ([] !== $queue) {
            $cur = array_shift($queue);
            ++$visited;
            foreach ($adjacency[$cur] as $next) {
                --$inDegree[$next];
                if (0 === $inDegree[$next]) {
                    $queue[] = $next;
                }
            }
        }
        if ($visited !== count($this->nodes)) {
            $errors[] = 'Cycle detected in dev/conf dependency graph.';
        }

        return $errors;
    }
}
