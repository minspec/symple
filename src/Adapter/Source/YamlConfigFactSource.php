<?php

declare(strict_types=1);

namespace Minspec\Symple\Adapter\Source;

use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Fact;
use Minspec\Symple\Contract\FactSource;
use Minspec\Symple\Contract\NodeId;
use Minspec\Symple\Contract\Observation;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Symfony\Component\Yaml\Yaml;

/**
 * Symfony YAML configuration FactSource (Disk + Buffer planes, strictly skipping `config/secrets/`).
 */
final class YamlConfigFactSource implements FactSource
{
    public function name(): string
    {
        return 'yaml_config';
    }

    public function plane(): Plane
    {
        return Plane::Disk;
    }

    public function observe(WorkspaceContext $context): Observation
    {
        $diskFiles = array_values(array_unique(array_merge(
            $context->fileStore->listFiles(['config'], '.yaml'),
            $context->fileStore->listFiles(['config'], '.yml'),
        )));
        sort($diskFiles, SORT_STRING);

        $bufferFiles = [];
        foreach ($context->bufferedPaths() as $rel) {
            if (str_starts_with($rel, 'config/') && (str_ends_with($rel, '.yaml') || str_ends_with($rel, '.yml'))) {
                $bufferFiles[$rel] = true;
            }
        }

        $diskNodes = [];
        $bufferNodes = [];
        $routeImports = [];
        $facts = [];
        $blindSpots = [];
        $hashes = [];
        $completeness = Completeness::Complete;

        foreach ($diskFiles as $rel) {
            if ($this->isSecretPath($rel)) {
                continue;
            }
            if (!$context->budget->consume(1)) {
                $completeness = Completeness::Partial;
                $blindSpots[] = new BlindSpot($this->name(), Plane::Disk, 'budget_exhausted', 'Budget exhausted while parsing YAML config.', $rel);
                break;
            }
            try {
                $raw = $context->fileStore->read($rel);
            } catch (\Throwable $e) {
                $completeness = Completeness::Partial;
                $blindSpots[] = new BlindSpot($this->name(), Plane::Disk, 'read_error', $e->getMessage(), $rel);
                continue;
            }
            $hashes['disk:'.$rel] = hash('sha256', $raw);
            if (!$this->parseYaml($rel, $raw, Plane::Disk, $diskNodes, $facts, $blindSpots, $routeImports)) {
                $completeness = Completeness::Partial;
            }
        }

        foreach (array_keys($bufferFiles) as $rel) {
            if ($this->isSecretPath($rel)) {
                continue;
            }
            if (!$context->budget->consume(1)) {
                $completeness = Completeness::Partial;
                $blindSpots[] = new BlindSpot($this->name(), Plane::Buffer, 'budget_exhausted', 'Budget exhausted while parsing buffered YAML config.', $rel);
                break;
            }
            $raw = $context->buffers[$rel];
            $hashes['buffer:'.$rel] = hash('sha256', $raw);
            if (!$this->parseYaml($rel, $raw, Plane::Buffer, $bufferNodes, $facts, $blindSpots, $routeImports)) {
                $completeness = Completeness::Partial;
            }
        }

        ksort($hashes, SORT_STRING);
        $meta = [];
        if ([] !== $bufferNodes) {
            $meta['plane_nodes'] = [Plane::Buffer->value => $bufferNodes];
        }
        if ([] !== $routeImports) {
            $meta['route_imports'] = $routeImports;
        }

        return new Observation(
            source: $this->name(),
            plane: Plane::Disk,
            completeness: $completeness,
            freshnessToken: hash('sha256', json_encode($hashes, JSON_THROW_ON_ERROR)),
            nodes: $diskNodes,
            facts: $facts,
            blindSpots: $blindSpots,
            meta: $meta,
        );
    }

    /**
     * @param array<string, array<string, mixed>>       $nodes
     * @param list<Fact>                                $facts
     * @param list<BlindSpot>                           $blindSpots
     * @param array<string, list<array<string, mixed>>> $routeImports
     */
    private function parseYaml(
        string $rel,
        string $raw,
        Plane $plane,
        array &$nodes,
        array &$facts,
        array &$blindSpots,
        array &$routeImports,
    ): bool {
        try {
            $parsed = Yaml::parse($raw, Yaml::PARSE_DATETIME_AS_STRING);
        } catch (\Throwable $e) {
            $blindSpots[] = new BlindSpot($this->name(), $plane, 'parse_incomplete', 'YAML parse error: '.$e->getMessage(), $rel);

            return false;
        }
        if (!is_array($parsed)) {
            return true;
        }

        if ('config/routes.yaml' === $rel || 'config/routes.yml' === $rel || str_starts_with($rel, 'config/routes/')) {
            // Import keys name loaders. Keep their scope without executing
            // them or treating their routes as disk declarations.
            foreach ($this->routeImports($parsed, $rel) as $import) {
                $routeImports[$plane->value][] = $import;
            }
            foreach ($parsed as $routeName => $def) {
                if (!is_string($routeName) || !is_array($def) || !isset($def['path'])) {
                    continue;
                }
                $routeId = NodeId::canonical('route', $routeName);
                $methods = [];
                if (isset($def['methods'])) {
                    foreach ((array) $def['methods'] as $m) {
                        $methods[] = strtoupper((string) $m);
                    }
                }
                $nodes[$routeId] = [
                    'id' => $routeId,
                    'kind' => 'route',
                    'name' => $routeName,
                    'path' => (string) $def['path'],
                    'methods' => $methods,
                    'file' => $rel,
                ];
            }
        }

        if (is_array($parsed['security']['firewalls'] ?? null)) {
            foreach ($parsed['security']['firewalls'] as $fwName => $fwDef) {
                if (!is_string($fwName) || !is_array($fwDef)) {
                    continue;
                }
                $fwId = NodeId::canonical('firewall', $fwName);
                $nodes[$fwId] = [
                    'id' => $fwId,
                    'kind' => 'firewall',
                    'name' => $fwName,
                    'pattern' => is_string($fwDef['pattern'] ?? null) ? $fwDef['pattern'] : null,
                    'security' => !array_key_exists('security', $fwDef) || false !== $fwDef['security'],
                    'file' => $rel,
                ];
            }
        }

        if (is_array($parsed['parameters'] ?? null)) {
            foreach (array_keys($parsed['parameters']) as $paramName) {
                if (!is_string($paramName) || '' === $paramName) {
                    continue;
                }
                $paramId = NodeId::canonical('parameter', $paramName);
                $nodes[$paramId] = [
                    'id' => $paramId,
                    'kind' => 'parameter',
                    'name' => $paramName,
                    'file' => $rel,
                ];
            }
        }

        if (is_array($parsed['framework']['workflows'] ?? null)) {
            foreach ($parsed['framework']['workflows'] as $wfName => $wfDef) {
                if (!is_string($wfName) || !is_array($wfDef)) {
                    continue;
                }
                $wfId = NodeId::canonical('workflow', $wfName);
                $nodes[$wfId] = ['id' => $wfId, 'kind' => 'workflow', 'name' => $wfName, 'file' => $rel];
                foreach ((array) ($wfDef['supports'] ?? []) as $entityClass) {
                    if (is_string($entityClass) && '' !== $entityClass) {
                        $facts[] = new Fact($wfId, 'governs_entity', NodeId::canonical('entity', $entityClass), $plane, Certainty::Proven, $this->name(), ['file' => $rel]);
                    }
                }
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $routes
     *
     * @return iterable<array<string, mixed>>
     */
    private function routeImports(array $routes, string $rel): iterable
    {
        foreach ($routes as $name => $def) {
            if (!is_string($name) || !is_array($def)) {
                continue;
            }
            if (str_starts_with($name, 'when@')) {
                yield from $this->routeImports($def, $rel);
                continue;
            }
            if (!isset($def['resource'])) {
                continue;
            }

            $resource = is_array($def['resource']) ? ($def['resource']['path'] ?? null) : $def['resource'];
            // The PHP source already indexes local controllers. A plain
            // attribute import cannot explain every missing compiled route.
            if ('attribute' === ($def['type'] ?? null) && is_string($resource)
                && str_starts_with($resource, str_repeat('../', substr_count($rel, '/')).'src/')
                && '' === ($def['name_prefix'] ?? '') && in_array($def['prefix'] ?? '', ['', '/'], true)) {
                continue;
            }

            yield [
                'file' => $rel,
                'import' => $name,
                'bundle_resource' => is_string($resource) && str_starts_with($resource, '@') ? $resource : null,
                'prefix' => $def['prefix'] ?? '',
                'name_prefix' => $def['name_prefix'] ?? '',
            ];
        }
    }

    private function isSecretPath(string $rel): bool
    {
        return 'config/secrets' === $rel || str_starts_with($rel, 'config/secrets/');
    }
}
