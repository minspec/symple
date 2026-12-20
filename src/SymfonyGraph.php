<?php

declare(strict_types=1);

namespace Minspec\Symple;

use Minspec\Symple\Preparation\PreparationSnapshot;

/**
 * Freshness-verified query engine over Symple's prepared Symfony semantic graph
 * (`<state_dir>/mago/symfony-graph.dev.json`) without booting application PHP.
 */
final class SymfonyGraph
{
    public const VALID_ACTIONS = ['summary', 'search', 'node', 'neighbors', 'impact'];
    public const VALID_KINDS = [
        'service', 'symbol', 'route', 'template', 'event', 'command', 'message', 'attribute',
        'entity', 'permission', 'form', 'component', 'config', 'parameter',
        'translation', 'stimulus', 'workflow', 'firewall', 'env_var', 'test',
    ];
    public const VALID_DIRECTIONS = ['in', 'out', 'both'];

    public const KIND_PRIORITY = [
        'route' => 0,
        'template' => 1,
        'component' => 2,
        'stimulus' => 3,
        'event' => 4,
        'command' => 5,
        'message' => 6,
        'workflow' => 7,
        'entity' => 8,
        'form' => 9,
        'permission' => 10,
        'firewall' => 11,
        'translation' => 12,
        'config' => 13,
        'parameter' => 14,
        'env_var' => 15,
        'attribute' => 16,
        'service' => 17,
        'symbol' => 18,
        'test' => 19,
    ];

    private readonly PreparationSnapshot $snapshot;
    private readonly DocsIndex $docsIndex;

    public function __construct(
        private readonly ProjectInspector $inspector = new ProjectInspector(),
        ?DocsIndex $docsIndex = null,
    ) {
        $this->snapshot = new PreparationSnapshot();
        $this->docsIndex = $docsIndex ?? new DocsIndex($inspector);
    }

    /**
     * @param list<string> $edgeKinds
     *
     * @return array<string, mixed>
     */
    public function query(
        string $directory,
        string $action = 'summary',
        string $query = '',
        string $kind = '',
        string $direction = 'both',
        array $edgeKinds = [],
        ?int $depth = null,
        int $limit = 50,
        bool $includeDocs = true,
    ): array {
        $action = strtolower(trim($action));
        if (!in_array($action, self::VALID_ACTIONS, true)) {
            throw new \InvalidArgumentException('Graph action must be one of: '.implode(', ', self::VALID_ACTIONS).'.');
        }

        $kind = strtolower(trim($kind));
        if ('' !== $kind && !in_array($kind, self::VALID_KINDS, true)) {
            throw new \InvalidArgumentException('Node kind must be one of: '.implode(', ', self::VALID_KINDS).'.');
        }

        $direction = 'impact' === $action ? 'in' : strtolower(trim($direction));
        if (!in_array($direction, self::VALID_DIRECTIONS, true)) {
            throw new \InvalidArgumentException('Graph direction must be one of: in, out, both.');
        }

        $effectiveDepth = $depth ?? ('impact' === $action ? 3 : 1);
        if ($effectiveDepth < 1 || $effectiveDepth > 6) {
            throw new \InvalidArgumentException('Graph depth must be between 1 and 6.');
        }
        if ($limit < 1 || $limit > 200) {
            throw new \InvalidArgumentException('Graph limit must be between 1 and 200.');
        }

        $normalizedQuery = trim($query);
        if (in_array($action, ['node', 'neighbors', 'impact'], true) && '' === $normalizedQuery) {
            throw new \InvalidArgumentException(sprintf("Graph action '%s' requires a non-empty semantic node query.", $action));
        }

        $normalizedEdgeKinds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $v): string => is_string($v) ? strtolower(trim($v)) : '', $edgeKinds),
            static fn (string $v): bool => '' !== $v,
        )));
        sort($normalizedEdgeKinds, SORT_STRING);

        $root = $this->inspector->root($directory);
        $layout = $this->snapshot->layout($root);
        $paths = PreparationSnapshot::pathsFor($layout['state_dir']);
        $before = $this->snapshot->readiness($root);

        if (!$before['enabled'] || !$before['fresh'] || !is_string($before['generation'] ?? null)) {
            return $this->incomplete($action, $normalizedQuery, $before['summary'] ?? 'Symfony semantic graph is not prepared.');
        }

        $generation = $before['generation'];
        try {
            $raw = $this->snapshot->readFile($root, $paths['graph'], PreparationSnapshot::MAX_OUTPUT_BYTES);
            $data = json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return $this->incomplete(
                $action,
                $normalizedQuery,
                'Prepared Symfony semantic graph is missing or unreadable. Run symple prepare --trust-project-code.',
            );
        }

        if (!is_array($data)
            || '1' !== ($data['schema_version'] ?? null)
            || !is_array($data['nodes'] ?? null)
            || !is_array($data['edges'] ?? null)) {
            return $this->incomplete($action, $normalizedQuery, 'Prepared Symfony semantic graph has an unsupported schema.');
        }

        $after = $this->snapshot->readiness($root);
        if (!$after['enabled'] || !$after['fresh'] || ($after['generation'] ?? null) !== $generation) {
            return $this->incomplete(
                $action,
                $normalizedQuery,
                'Symfony preparation changed during graph inspection. Repeat after preparation completes.',
            );
        }

        /** @var array<string, array<string, mixed>> $nodes */
        $nodes = $data['nodes'];
        /** @var list<array<string, mixed>> $edges */
        $edges = $data['edges'];
        $sources = is_array($data['sources'] ?? null) ? $data['sources'] : [];
        /** @var list<array<string, mixed>> $incompleteFiles */
        $incompleteFiles = is_array($data['incomplete_files'] ?? null) ? array_values($data['incomplete_files']) : [];
        /** @var list<array<string, mixed>> $dynamicEdges */
        $dynamicEdges = is_array($data['dynamic_edges'] ?? null) ? array_values($data['dynamic_edges']) : [];
        $graphComplete = is_bool($data['graph_complete'] ?? null) ? $data['graph_complete'] : [] === $incompleteFiles;

        return match ($action) {
            'summary' => $this->summaryResult($nodes, $edges, $sources, $generation, $graphComplete, $incompleteFiles, $dynamicEdges),
            'search' => $this->searchResult($nodes, $sources, $generation, $normalizedQuery, $kind, $limit, $graphComplete, $incompleteFiles, $dynamicEdges),
            'node' => $this->nodeResult($root, $nodes, $edges, $sources, $generation, $normalizedQuery, $kind, $graphComplete, $incompleteFiles, $dynamicEdges, $includeDocs),
            'neighbors', 'impact' => $this->traverseResult(
                $root,
                $action,
                $nodes,
                $edges,
                $sources,
                $generation,
                $normalizedQuery,
                $kind,
                $direction,
                $normalizedEdgeKinds,
                $effectiveDepth,
                $limit,
                $graphComplete,
                $incompleteFiles,
                $dynamicEdges,
                $includeDocs,
            ),
        };
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param list<array<string, mixed>>          $edges
     * @param array<string, mixed>                $sources
     * @param list<array<string, mixed>>          $incompleteFiles
     * @param list<array<string, mixed>>          $dynamicEdges
     *
     * @return array<string, mixed>
     */
    private function summaryResult(
        array $nodes,
        array $edges,
        array $sources,
        string $generation,
        bool $graphComplete,
        array $incompleteFiles,
        array $dynamicEdges,
    ): array {
        $countsByKind = [];
        foreach ($nodes as $node) {
            $k = (string) ($node['kind'] ?? 'unknown');
            $countsByKind[$k] = ($countsByKind[$k] ?? 0) + 1;
        }
        ksort($countsByKind, SORT_STRING);

        $edgeCounts = [];
        foreach ($edges as $edge) {
            $k = (string) ($edge['kind'] ?? 'unknown');
            $edgeCounts[$k] = ($edgeCounts[$k] ?? 0) + 1;
        }
        ksort($edgeCounts, SORT_STRING);

        return [
            'status' => 'completed',
            'summary' => sprintf('Symfony semantic graph has %d nodes and %d edges.', count($nodes), count($edges)),
            'action' => 'summary',
            'complete' => true,
            'graph_complete' => $graphComplete,
            'preparation_generation' => $generation,
            'total_nodes' => count($nodes),
            'total_edges' => count($edges),
            'counts_by_kind' => [] === $countsByKind ? new \stdClass() : $countsByKind,
            'edge_counts_by_kind' => [] === $edgeCounts ? new \stdClass() : $edgeCounts,
            'incomplete_files' => $incompleteFiles,
            'dynamic_edges' => $dynamicEdges,
            'sources' => $sources,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param array<string, mixed>                $sources
     * @param list<array<string, mixed>>          $incompleteFiles
     * @param list<array<string, mixed>>          $dynamicEdges
     *
     * @return array<string, mixed>
     */
    private function searchResult(
        array $nodes,
        array $sources,
        string $generation,
        string $query,
        string $kind,
        int $limit,
        bool $graphComplete,
        array $incompleteFiles,
        array $dynamicEdges,
    ): array {
        $needle = strtolower(ltrim($query, '\\'));
        $matched = [];
        $countsByKind = [];
        foreach ($nodes as $id => $node) {
            $nodeKind = (string) ($node['kind'] ?? '');
            if ('' !== $kind && $nodeKind !== $kind) {
                continue;
            }
            if ('' !== $needle) {
                $haystacks = [
                    strtolower($id),
                    strtolower((string) ($node['name'] ?? '')),
                    strtolower((string) ($node['class'] ?? '')),
                    strtolower((string) ($node['path'] ?? '')),
                    strtolower((string) ($node['file'] ?? '')),
                    strtolower((string) ($node['config_file'] ?? '')),
                ];
                $found = false;
                foreach ($haystacks as $haystack) {
                    if ('' !== $haystack && str_contains($haystack, $needle)) {
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    continue;
                }
            }
            $countsByKind[$nodeKind] = ($countsByKind[$nodeKind] ?? 0) + 1;
            $matched[] = $this->normalizeNode($node);
        }
        ksort($countsByKind, SORT_STRING);
        $total = count($matched);
        $sliced = array_slice($matched, 0, $limit);

        return [
            'status' => 'completed',
            'summary' => sprintf('Matched %d graph node(s) (showing %d).', $total, count($sliced)),
            'action' => 'search',
            'query' => $query,
            'kind' => '' === $kind ? null : $kind,
            'complete' => true,
            'graph_complete' => $graphComplete,
            'incomplete_files_count' => count($incompleteFiles),
            'dynamic_edges_count' => count($dynamicEdges),
            'preparation_generation' => $generation,
            'total' => $total,
            'truncated' => $total > count($sliced),
            'counts_by_kind' => [] === $countsByKind ? new \stdClass() : $countsByKind,
            'nodes' => $sliced,
            'sources' => $sources,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param list<array<string, mixed>>          $edges
     * @param array<string, mixed>                $sources
     * @param list<array<string, mixed>>          $incompleteFiles
     * @param list<array<string, mixed>>          $dynamicEdges
     *
     * @return array<string, mixed>
     */
    private function nodeResult(
        string $root,
        array $nodes,
        array $edges,
        array $sources,
        string $generation,
        string $query,
        string $kind,
        bool $graphComplete,
        array $incompleteFiles,
        array $dynamicEdges,
        bool $includeDocs,
    ): array {
        [$resolvedId, $relatedIds] = $this->resolveNodeId($nodes, $query, $kind);
        if (null === $resolvedId) {
            return [
                'status' => 'completed',
                'summary' => sprintf("No graph node matches '%s'.", $query),
                'action' => 'node',
                'query' => $query,
                'found' => false,
                'ambiguous' => false,
                'candidates' => [],
                'complete' => true,
                'graph_complete' => $graphComplete,
                'incomplete_files_count' => count($incompleteFiles),
                'dynamic_edges' => [],
                'doc_references' => [],
                'preparation_generation' => $generation,
                'node' => null,
                'outgoing' => [],
                'incoming' => [],
                'related' => $relatedIds,
                'sources' => $sources,
            ];
        }

        $outgoing = [];
        $incoming = [];
        foreach ($edges as $edge) {
            if (($edge['from'] ?? null) === $resolvedId) {
                $outgoing[] = $edge;
            }
            if (($edge['to'] ?? null) === $resolvedId) {
                $incoming[] = $edge;
            }
        }
        $nodeDynamic = array_values(array_filter(
            $dynamicEdges,
            static fn (array $d): bool => ($d['from'] ?? null) === $resolvedId,
        ));
        $docRefs = $includeDocs ? $this->docsIndex->referencesForTargets($root, [$resolvedId]) : [];

        $allCandidates = [$resolvedId, ...$relatedIds];

        return [
            'status' => 'completed',
            'summary' => sprintf(
                "Resolved graph node '%s' (%d outgoing, %d incoming edge(s)).",
                $resolvedId,
                count($outgoing),
                count($incoming),
            ),
            'action' => 'node',
            'query' => $query,
            'found' => true,
            'ambiguous' => count($allCandidates) > 1,
            'candidates' => $allCandidates,
            'complete' => true,
            'graph_complete' => $graphComplete,
            'incomplete_files_count' => count($incompleteFiles),
            'dynamic_edges' => $nodeDynamic,
            'doc_references' => $docRefs,
            'preparation_generation' => $generation,
            'node' => $this->normalizeNode($nodes[$resolvedId]),
            'outgoing' => $outgoing,
            'incoming' => $incoming,
            'related' => $relatedIds,
            'sources' => $sources,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param list<array<string, mixed>>          $edges
     * @param array<string, mixed>                $sources
     * @param list<string>                        $edgeKinds
     * @param list<array<string, mixed>>          $incompleteFiles
     * @param list<array<string, mixed>>          $dynamicEdges
     *
     * @return array<string, mixed>
     */
    private function traverseResult(
        string $root,
        string $action,
        array $nodes,
        array $edges,
        array $sources,
        string $generation,
        string $query,
        string $kind,
        string $direction,
        array $edgeKinds,
        int $depth,
        int $limit,
        bool $graphComplete,
        array $incompleteFiles,
        array $dynamicEdges,
        bool $includeDocs,
    ): array {
        [$rootId, $relatedIds] = $this->resolveNodeId($nodes, $query, $kind);
        if (null === $rootId) {
            return [
                'status' => 'completed',
                'summary' => sprintf("No graph node matches '%s'.", $query),
                'action' => $action,
                'query' => $query,
                'direction' => $direction,
                'depth' => $depth,
                'edge_kinds' => $edgeKinds,
                'found' => false,
                'ambiguous' => false,
                'candidates' => [],
                'complete' => true,
                'graph_complete' => $graphComplete,
                'incomplete_files_count' => count($incompleteFiles),
                'dynamic_edges' => [],
                'doc_references' => [],
                'preparation_generation' => $generation,
                'root' => null,
                'nodes' => [],
                'edges' => [],
                'related' => $relatedIds,
                'truncated' => false,
                'sources' => $sources,
            ];
        }

        $allowedEdgeKinds = [] === $edgeKinds ? null : array_fill_keys($edgeKinds, true);
        $outAdj = [];
        $inAdj = [];
        foreach ($edges as $edge) {
            $eKind = (string) ($edge['kind'] ?? '');
            if (null !== $allowedEdgeKinds && !isset($allowedEdgeKinds[$eKind])) {
                continue;
            }
            $from = (string) ($edge['from'] ?? '');
            $to = (string) ($edge['to'] ?? '');
            if ('' === $from || '' === $to) {
                continue;
            }
            $outAdj[$from][] = $edge;
            $inAdj[$to][] = $edge;
        }

        $visited = [$rootId => 0];
        $queue = [[$rootId, 0]];
        $collectedEdges = [];
        $truncated = false;

        while ([] !== $queue) {
            [$current, $dist] = array_shift($queue);
            if ($dist >= $depth) {
                continue;
            }
            $candidates = [];
            if ('out' === $direction || 'both' === $direction) {
                foreach ($outAdj[$current] ?? [] as $edge) {
                    $candidates[] = [$edge, (string) $edge['to']];
                }
            }
            if ('in' === $direction || 'both' === $direction) {
                foreach ($inAdj[$current] ?? [] as $edge) {
                    $candidates[] = [$edge, (string) $edge['from']];
                }
            }
            foreach ($candidates as [$edge, $next]) {
                $edgeSig = json_encode($edge, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                if (!isset($visited[$next])) {
                    if (count($visited) >= $limit) {
                        $truncated = true;
                        continue;
                    }
                    $visited[$next] = $dist + 1;
                    $queue[] = [$next, $dist + 1];
                }
                if (isset($visited[$next])) {
                    $collectedEdges[$edgeSig] = $edge;
                }
            }
        }

        ksort($visited, SORT_STRING);
        $resultNodes = [];
        foreach (array_keys($visited) as $id) {
            if (isset($nodes[$id])) {
                $resultNodes[] = $this->normalizeNode($nodes[$id]);
            }
        }
        $resultEdges = array_values($collectedEdges);
        usort($resultEdges, static function (array $left, array $right): int {
            return [$left['from'], $left['kind'], $left['to'], $left['meta']['line'] ?? -1, $left['meta']['position'] ?? -1]
                <=> [$right['from'], $right['kind'], $right['to'], $right['meta']['line'] ?? -1, $right['meta']['position'] ?? -1];
        });
        $rootKind = (string) ($nodes[$rootId]['kind'] ?? '');
        $relevantDynamicKinds = match ($rootKind) {
            'route' => ['references_route' => true],
            'template' => ['renders' => true, 'extends' => true, 'includes' => true, 'imports' => true, 'uses_template' => true],
            'component' => ['uses_component' => true],
            'event' => ['dispatches_event' => true],
            'message' => ['dispatches_message' => true],
            default => [],
        };
        $relevantDynamic = array_values(array_filter(
            $dynamicEdges,
            static fn (array $d): bool => isset($visited[(string) ($d['from'] ?? '')])
                || ('in' === $direction && isset($relevantDynamicKinds[(string) ($d['kind'] ?? '')])),
        ));
        $docRefs = $includeDocs ? $this->docsIndex->referencesForTargets($root, array_keys($visited)) : [];

        $allCandidates = [$rootId, ...$relatedIds];

        return [
            'status' => 'completed',
            'summary' => sprintf(
                "Traversed %s from '%s' (depth %d, direction %s): %d node(s), %d edge(s).",
                $action,
                $rootId,
                $depth,
                $direction,
                count($resultNodes),
                count($resultEdges),
            ),
            'action' => $action,
            'query' => $query,
            'direction' => $direction,
            'depth' => $depth,
            'edge_kinds' => $edgeKinds,
            'found' => true,
            'ambiguous' => count($allCandidates) > 1,
            'candidates' => $allCandidates,
            'complete' => true,
            'graph_complete' => $graphComplete,
            'incomplete_files_count' => count($incompleteFiles),
            'dynamic_edges' => $relevantDynamic,
            'doc_references' => $docRefs,
            'preparation_generation' => $generation,
            'root' => $this->normalizeNode($nodes[$rootId]),
            'nodes' => $resultNodes,
            'edges' => $resultEdges,
            'related' => $relatedIds,
            'truncated' => $truncated,
            'sources' => $sources,
        ];
    }

    /**
     * Pure resolution boundary: resolve an exact node ID or bare name/class against
     * an in-memory node map, returning `[?primaryId, relatedIds]` sorted by KIND_PRIORITY.
     *
     * @param array<string, array<string, mixed>> $nodes
     *
     * @return array{0: ?string, 1: list<string>}
     */
    public function resolveCandidates(array $nodes, string $query, string $kind = ''): array
    {
        return $this->resolveNodeId($nodes, $query, strtolower(trim($kind)));
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     *
     * @return array{0: ?string, 1: list<string>}
     */
    private function resolveNodeId(array $nodes, string $query, string $kind): array
    {
        $trimmed = trim($query);
        // 1. Exact typed ID match (e.g., "route:development_home", "service:App\Contract").
        if (isset($nodes[$trimmed])) {
            return [$trimmed, []];
        }
        $normalized = ltrim($trimmed, '\\');
        if (isset($nodes[$normalized])) {
            return [$normalized, []];
        }

        // Case-insensitive exact ID match.
        $lowered = strtolower($normalized);
        foreach (array_keys($nodes) as $id) {
            if (strtolower($id) === $lowered) {
                return [$id, []];
            }
        }

        // 2. If kind is specified, look up `<kind>:<normalized>`.
        if ('' !== $kind) {
            $prefixed = $kind.':'.$normalized;
            if (isset($nodes[$prefixed])) {
                return [$prefixed, []];
            }
            $lowerPrefixed = strtolower($prefixed);
            foreach (array_keys($nodes) as $id) {
                if (strtolower($id) === $lowerPrefixed) {
                    return [$id, []];
                }
            }
        }

        // 3. Bare name / class match across candidate kinds.
        $candidates = [];
        foreach ($nodes as $id => $node) {
            $nodeKind = (string) ($node['kind'] ?? '');
            if ('' !== $kind && $nodeKind !== $kind) {
                continue;
            }
            $name = ltrim((string) ($node['name'] ?? ''), '\\');
            $class = is_string($node['class'] ?? null) ? ltrim($node['class'], '\\') : null;
            if (strtolower($name) === $lowered || (null !== $class && strtolower($class) === $lowered)) {
                $candidates[] = $id;
            }
        }
        if ([] === $candidates) {
            return [null, []];
        }

        usort($candidates, static function (string $a, string $b) use ($nodes): int {
            $pa = self::KIND_PRIORITY[(string) ($nodes[$a]['kind'] ?? '')] ?? 99;
            $pb = self::KIND_PRIORITY[(string) ($nodes[$b]['kind'] ?? '')] ?? 99;

            return [$pa, $a] <=> [$pb, $b];
        });

        $primary = array_shift($candidates);

        return [$primary, $candidates];
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>
     */
    private function normalizeNode(array $node): array
    {
        if (array_key_exists('tags', $node) && [] === $node['tags']) {
            $node['tags'] = new \stdClass();
        }

        return $node;
    }

    /** @return array<string, mixed> */
    private function incomplete(string $action, string $query, string $reason): array
    {
        return [
            'status' => 'incomplete',
            'summary' => $reason,
            'action' => $action,
            'query' => $query,
            'found' => false,
            'complete' => false,
            'preparation_generation' => null,
            'reason' => $reason,
            'next_steps' => [
                'In an authorized, trusted application, run symple prepare --trust-project-code in its PHP environment.',
            ],
        ];
    }
}
