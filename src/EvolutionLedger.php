<?php

declare(strict_types=1);

namespace Minspec\Symple;

use Minspec\Symple\Preparation\PreparationSnapshot;

/**
 * Bounded, append-only semantic evolution ledger stored in
 * `<state_dir>/mago/evolution-ledger.jsonl`.
 *
 * Records sanitized structural snapshots and diffs across `symple prepare` runs
 * so arriving agents immediately see how the application's topology, anomaly
 * surface, and ecosystem capabilities are evolving over time (zero secrets).
 */
final class EvolutionLedger
{
    private const MAX_ENTRIES = 100;
    private const MAX_TRACKED_IDS = 5000;
    private const MAX_LEDGER_BYTES = 16 * 1024 * 1024;

    /**
     * Record a new preparation snapshot and return the computed entry (including delta vs previous).
     *
     * @param array<string, mixed>       $graph
     * @param array<string, mixed>       $ecosystem
     * @param list<array<string, mixed>> $anomalies
     *
     * @return array<string, mixed>
     */
    public function record(
        string $root,
        string $stateDir,
        string $preparationId,
        string $graphSha256,
        array $graph,
        array $ecosystem,
        array $anomalies,
    ): array {
        $paths = PreparationSnapshot::pathsFor($stateDir);
        $ledgerPath = $root.'/'.$paths['evolution'];
        $existing = $this->readEntries($ledgerPath);
        $previous = [] !== $existing ? end($existing) : null;

        /** @var array<string, array<string, mixed>> $nodes */
        $nodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];
        $edges = is_array($graph['edges'] ?? null) ? $graph['edges'] : [];
        $countsByKind = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $k = (string) ($node['kind'] ?? 'unknown');
            $countsByKind[$k] = ($countsByKind[$k] ?? 0) + 1;
        }
        ksort($countsByKind, SORT_STRING);

        $nodeIds = array_keys($nodes);
        sort($nodeIds, SORT_STRING);
        $truncatedIds = count($nodeIds) > self::MAX_TRACKED_IDS;
        if ($truncatedIds) {
            $nodeIds = array_slice($nodeIds, 0, self::MAX_TRACKED_IDS);
        }

        $anomalyKeys = [];
        $anomalyCounts = ['high' => 0, 'medium' => 0, 'low' => 0];
        foreach ($anomalies as $item) {
            $sev = (string) ($item['severity'] ?? 'low');
            if (isset($anomalyCounts[$sev])) {
                ++$anomalyCounts[$sev];
            }
            $anomalyKeys[] = sprintf(
                '%s:%s:%s',
                (string) ($item['category'] ?? 'unknown'),
                $sev,
                (string) ($item['target'] ?? ''),
            );
        }
        $anomalyKeys = array_values(array_unique($anomalyKeys));
        sort($anomalyKeys, SORT_STRING);

        $ecoPackages = is_array($ecosystem['detected_packages'] ?? null) ? $ecosystem['detected_packages'] : [];
        ksort($ecoPackages, SORT_STRING);

        $delta = null;
        if (is_array($previous)) {
            $prevIds = is_array($previous['node_ids'] ?? null) ? $previous['node_ids'] : [];
            $prevAnomalies = is_array($previous['anomaly_keys'] ?? null) ? $previous['anomaly_keys'] : [];
            $prevPkgs = is_array($previous['ecosystem_packages'] ?? null) ? $previous['ecosystem_packages'] : [];

            $addedNodes = array_values(array_diff($nodeIds, $prevIds));
            $removedNodes = array_values(array_diff($prevIds, $nodeIds));
            $newAnomalies = array_values(array_diff($anomalyKeys, $prevAnomalies));
            $resolvedAnomalies = array_values(array_diff($prevAnomalies, $anomalyKeys));
            $pkgChanges = $this->diffPackages($prevPkgs, $ecoPackages);

            $delta = [
                'previous_preparation_id' => $previous['preparation_id'] ?? null,
                'nodes_delta' => count($nodes) - (int) ($previous['total_nodes'] ?? 0),
                'edges_delta' => count($edges) - (int) ($previous['total_edges'] ?? 0),
                'added_nodes_count' => count($addedNodes),
                'removed_nodes_count' => count($removedNodes),
                'added_nodes' => array_slice($addedNodes, 0, 50),
                'removed_nodes' => array_slice($removedNodes, 0, 50),
                'new_anomalies' => array_slice($newAnomalies, 0, 50),
                'resolved_anomalies' => array_slice($resolvedAnomalies, 0, 50),
                'ecosystem_changes' => $pkgChanges,
            ];
        }

        $entry = [
            'schema_version' => 1,
            'recorded_at' => gmdate('c'),
            'preparation_id' => $preparationId,
            'graph_sha256' => $graphSha256,
            'graph_complete' => true === ($graph['graph_complete'] ?? true),
            'total_nodes' => count($nodes),
            'total_edges' => count($edges),
            'counts_by_kind' => [] === $countsByKind ? new \stdClass() : $countsByKind,
            'incomplete_files_count' => is_array($graph['incomplete_files'] ?? null) ? count($graph['incomplete_files']) : 0,
            'dynamic_edges_count' => is_array($graph['dynamic_edges'] ?? null) ? count($graph['dynamic_edges']) : 0,
            'anomaly_counts' => $anomalyCounts,
            'anomaly_keys' => $anomalyKeys,
            'ecosystem_packages' => [] === $ecoPackages ? new \stdClass() : $ecoPackages,
            'node_ids_truncated' => $truncatedIds,
            'node_ids' => $nodeIds,
            'delta' => $delta,
        ];

        // Deduplicate back-to-back identical graph + anomaly + ecosystem snapshots to keep history signal-rich.
        if (is_array($previous)
            && ($previous['graph_sha256'] ?? null) === $graphSha256
            && ($previous['anomaly_keys'] ?? null) === $anomalyKeys
            && ($previous['ecosystem_packages'] ?? null) === $ecoPackages) {
            return $previous;
        }

        $existing[] = $entry;
        if (count($existing) > self::MAX_ENTRIES) {
            $existing = array_slice($existing, -self::MAX_ENTRIES);
        }

        $dir = dirname($ledgerPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $lines = array_map(
            static fn (array $row): string => json_encode($row, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $existing,
        );
        $tmp = $ledgerPath.'.tmp.'.bin2hex(random_bytes(4));
        if (false !== file_put_contents($tmp, implode("\n", $lines)."\n")) {
            @rename($tmp, $ledgerPath);
        }

        return $entry;
    }

    /**
     * Read bounded evolution history without exposing bulky node_ids lists in query payloads.
     *
     * @return array<string, mixed>
     */
    public function history(string $root, string $stateDir, int $limit = 10): array
    {
        $limit = max(1, min(100, $limit));
        $paths = PreparationSnapshot::pathsFor($stateDir);
        $entries = $this->readEntries($root.'/'.$paths['evolution']);
        $total = count($entries);
        $recent = array_slice($entries, -$limit);

        $compact = array_map(static function (array $row): array {
            unset($row['node_ids']);

            return $row;
        }, $recent);

        // Identify recurring anomalies present across multiple consecutive snapshots.
        $freq = [];
        foreach ($recent as $row) {
            foreach ((array) ($row['anomaly_keys'] ?? []) as $key) {
                if (is_string($key)) {
                    $freq[$key] = ($freq[$key] ?? 0) + 1;
                }
            }
        }
        arsort($freq);
        $persistent = [];
        if (count($recent) >= 2) {
            foreach ($freq as $key => $count) {
                if ($count >= 2) {
                    $persistent[] = ['anomaly' => $key, 'seen_in_snapshots' => $count];
                }
            }
        }

        $latest = [] !== $compact ? end($compact) : null;
        $first = [] !== $compact ? $compact[0] : null;
        $trajectory = null;
        if (is_array($first) && is_array($latest) && count($compact) >= 2) {
            $trajectory = [
                'window_snapshots' => count($compact),
                'nodes_change' => (int) ($latest['total_nodes'] ?? 0) - (int) ($first['total_nodes'] ?? 0),
                'edges_change' => (int) ($latest['total_edges'] ?? 0) - (int) ($first['total_edges'] ?? 0),
                'high_anomalies_change' => (int) ($latest['anomaly_counts']['high'] ?? 0) - (int) ($first['anomaly_counts']['high'] ?? 0),
                'total_anomalies_change' => count((array) ($latest['anomaly_keys'] ?? [])) - count((array) ($first['anomaly_keys'] ?? [])),
            ];
        }

        return [
            'total_snapshots' => $total,
            'showing' => count($compact),
            'latest_delta' => is_array($latest) ? ($latest['delta'] ?? null) : null,
            'trajectory' => $trajectory,
            'persistent_anomalies' => array_slice($persistent, 0, 20),
            'snapshots' => $compact,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function readEntries(string $ledgerPath): array
    {
        if (is_link($ledgerPath) || !is_file($ledgerPath) || !is_readable($ledgerPath)) {
            return [];
        }
        $size = filesize($ledgerPath);
        if (false === $size || $size > self::MAX_LEDGER_BYTES) {
            return [];
        }
        $lines = file($ledgerPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }
        $out = [];
        foreach ($lines as $line) {
            try {
                $decoded = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $out[] = $decoded;
                }
            } catch (\Throwable) {
                // Skip damaged trailing lines gracefully.
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $prev
     * @param array<string, mixed> $curr
     *
     * @return list<array<string, mixed>>
     */
    private function diffPackages(array $prev, array $curr): array
    {
        $changes = [];
        $all = array_unique(array_merge(array_keys($prev), array_keys($curr)));
        sort($all, SORT_STRING);
        foreach ($all as $pkg) {
            $old = $prev[$pkg] ?? null;
            $new = $curr[$pkg] ?? null;
            if ($old !== $new) {
                $changes[] = ['package' => $pkg, 'from' => $old, 'to' => $new];
            }
        }

        return $changes;
    }
}
