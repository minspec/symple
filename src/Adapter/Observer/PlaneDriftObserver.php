<?php

declare(strict_types=1);

namespace Minspec\Symple\Adapter\Observer;

use Minspec\Symple\Contract\Assessment;
use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Finding;
use Minspec\Symple\Contract\Observer;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Engine\WorkspaceModel;

/**
 * Observer detecting divergence across truth planes (Buffer vs Disk, Buffer vs Compiled,
 * Buffer vs Runtime, and Disk vs Compiled) without forcing planes into false consensus.
 */
final class PlaneDriftObserver implements Observer
{
    public function name(): string
    {
        return 'plane_drift';
    }

    public function analyze(WorkspaceModel $model, Budget $budget): Assessment
    {
        if (!$budget->consume(1)) {
            return new Assessment(
                observer: $this->name(),
                completeness: Completeness::Unavailable,
                blindSpots: [
                    new BlindSpot($this->name(), Plane::Disk, 'budget_exhausted', 'Budget exhausted before analyzing cross-plane drift.'),
                ],
            );
        }

        $findings = [];
        $bufferedFiles = array_fill_keys($model->context()->bufferedPaths(), true);

        $bufferRoutes = $model->nodes(Plane::Buffer, 'route');
        $diskRoutes = $model->nodes(Plane::Disk, 'route');
        $compiledRoutes = $model->nodes(Plane::Compiled, 'route');
        $runtimeRoutes = $model->nodes(Plane::Runtime, 'route');

        // 1. Buffer vs Disk drift (scoped to buffered files).
        if ([] !== $bufferedFiles) {
            $diskRoutesFromBufferedFiles = array_filter(
                $diskRoutes,
                static fn (array $n): bool => is_string($n['file'] ?? null) && isset($bufferedFiles[$n['file']]),
            );

            foreach ($bufferRoutes as $id => $node) {
                if (!isset($diskRoutesFromBufferedFiles[$id])) {
                    $findings[] = new Finding(
                        category: 'plane_drift',
                        severity: 'medium',
                        target: $id,
                        plane: Plane::Buffer,
                        certainty: Certainty::Proven,
                        source: $this->name(),
                        message: sprintf('Unsaved buffer declares %s which does not exist on disk yet.', $id),
                        evidence: ['planes' => ['buffer', 'disk'], 'file' => $node['file'] ?? null, 'change' => 'added_in_buffer'],
                        recommendedAction: 'Save buffer changes and update references across disk templates/config.',
                    );
                }
            }
            foreach ($diskRoutesFromBufferedFiles as $id => $node) {
                if (!isset($bufferRoutes[$id])) {
                    $findings[] = new Finding(
                        category: 'plane_drift',
                        severity: 'high',
                        target: $id,
                        plane: Plane::Buffer,
                        certainty: Certainty::Proven,
                        source: $this->name(),
                        message: sprintf('Unsaved buffer removes or renames %s which still exists on disk.', $id),
                        evidence: ['planes' => ['buffer', 'disk'], 'file' => $node['file'] ?? null, 'change' => 'removed_in_buffer'],
                        recommendedAction: 'Update callers referencing the old disk route before saving.',
                    );
                }
            }

            // 2. Buffer vs Compiled drift.
            if ([] !== $compiledRoutes) {
                foreach ($bufferRoutes as $id => $node) {
                    if (!isset($compiledRoutes[$id])) {
                        $findings[] = new Finding(
                            category: 'plane_drift',
                            severity: 'medium',
                            target: $id,
                            plane: Plane::Buffer,
                            certainty: Certainty::Proven,
                            source: $this->name(),
                            message: sprintf('Unsaved buffer introduces %s which is absent from the compiled router.', $id),
                            evidence: ['planes' => ['buffer', 'compiled'], 'file' => $node['file'] ?? null, 'change' => 'missing_in_compiled'],
                            recommendedAction: 'Re-run `symple prepare --trust-project-code` after saving.',
                        );
                    }
                }
                foreach ($diskRoutesFromBufferedFiles as $id => $node) {
                    if (!isset($bufferRoutes[$id]) && isset($compiledRoutes[$id])) {
                        $findings[] = new Finding(
                            category: 'plane_drift',
                            severity: 'high',
                            target: $id,
                            plane: Plane::Buffer,
                            certainty: Certainty::Proven,
                            source: $this->name(),
                            message: sprintf('Unsaved buffer removes %s while the compiled router still serves it.', $id),
                            evidence: ['planes' => ['buffer', 'compiled'], 'file' => $node['file'] ?? null, 'change' => 'stale_in_compiled'],
                            recommendedAction: 'Re-run `symple prepare --trust-project-code` after saving.',
                        );
                    }
                }
            }

            // 3. Buffer vs Runtime drift.
            if ([] !== $runtimeRoutes) {
                foreach ($diskRoutesFromBufferedFiles as $id => $node) {
                    if (!isset($bufferRoutes[$id]) && isset($runtimeRoutes[$id])) {
                        $findings[] = new Finding(
                            category: 'plane_drift',
                            severity: 'high',
                            target: $id,
                            plane: Plane::Buffer,
                            certainty: Certainty::Proven,
                            source: $this->name(),
                            message: sprintf('Unsaved buffer removes %s while the live runtime observation still serves %s.', $id, (string) ($runtimeRoutes[$id]['path'] ?? $id)),
                            evidence: [
                                'planes' => ['buffer', 'runtime'],
                                'file' => $node['file'] ?? null,
                                'change' => 'stale_in_runtime',
                                'runtime_path' => $runtimeRoutes[$id]['path'] ?? null,
                                'runtime_status' => $runtimeRoutes[$id]['last_status'] ?? null,
                            ],
                            recommendedAction: 'Verify live requests and update any links before deploying.',
                        );
                    }
                }
            }
        }

        // 4. Disk vs Compiled drift (even without unsaved buffers).
        $blindSpots = [];
        if ([] !== $compiledRoutes) {
            foreach ($diskRoutes as $id => $node) {
                if (!isset($compiledRoutes[$id])) {
                    $findings[] = new Finding(
                        category: 'plane_drift',
                        severity: 'medium',
                        target: $id,
                        plane: Plane::Disk,
                        certainty: Certainty::Proven,
                        source: $this->name(),
                        message: sprintf('Disk declares %s which is missing from the compiled container/router.', $id),
                        evidence: ['planes' => ['disk', 'compiled'], 'file' => $node['file'] ?? null, 'change' => 'disk_only'],
                        recommendedAction: 'Run `symple prepare --trust-project-code` to refresh compiled facts.',
                    );
                }
            }
            $imports = [];
            foreach ($model->observations() as $observation) {
                foreach ($observation->meta['route_imports'][Plane::Disk->value] ?? [] as $import) {
                    $imports[] = $import;
                }
            }
            $declared = array_fill_keys(array_column($model->facts(Plane::Compiled, relation: 'declares_route'), 'object'), true);
            foreach ($compiledRoutes as $id => $node) {
                if (isset($diskRoutes[$id])) {
                    continue;
                }
                // A bundle or custom loader may contribute routes with names
                // unrelated to its YAML key. Absence from the index alone does
                // not establish a deletion when an import could supply it.
                if (!isset($declared[$id]) && !isset($node['file'])) {
                    foreach ($imports as $import) {
                        if (isset($node['config_file']) && ($node['config_file'] !== $import['file'] || $node['name'] !== $import['import'])) {
                            continue;
                        }
                        if ($this->couldImport($node, $import)) {
                            $blindSpots[] = new BlindSpot(
                                source: $this->name(),
                                plane: Plane::Disk,
                                kind: 'route_import',
                                reason: sprintf('Compiled %s may be supplied by route import "%s". Its declarations were not indexed.', $id, $import['import']),
                                location: $import['file'],
                                meta: ['target' => $id] + $import,
                            );
                            continue 2;
                        }
                    }
                }
                if ([] !== $diskRoutes) {
                    $findings[] = new Finding(
                        category: 'plane_drift',
                        severity: 'medium',
                        target: $id,
                        plane: Plane::Compiled,
                        certainty: Certainty::Proven,
                        source: $this->name(),
                        message: sprintf('Compiled router contains %s with no matching declaration indexed on disk.', $id),
                        evidence: ['planes' => ['disk', 'compiled'], 'change' => 'compiled_only'],
                        recommendedAction: 'Run `symple prepare --trust-project-code` to refresh compiled facts.',
                    );
                }
            }
        }

        $upstreamIncomplete = Completeness::Complete !== $model->completeness();

        return new Assessment(
            observer: $this->name(),
            completeness: $upstreamIncomplete || [] !== $blindSpots ? Completeness::Partial : Completeness::Complete,
            findings: $findings,
            blindSpots: [...($upstreamIncomplete ? $model->blindSpots() : []), ...$blindSpots],
        );
    }

    /**
     * Symfony supports localized prefixes and parameter placeholders. Only
     * rule out a loader when a concrete name or path prefix cannot match.
     *
     * @param array<string, mixed> $node
     * @param array<string, mixed> $import
     */
    private function couldImport(array $node, array $import): bool
    {
        $namePrefix = $import['name_prefix'];
        if (is_string($namePrefix) && !str_contains($namePrefix, '%') && !str_starts_with($node['name'], $namePrefix)) {
            return false;
        }
        if (!is_string($node['path'] ?? null)) {
            return true;
        }
        foreach ((array) $import['prefix'] as $prefix) {
            if (!is_string($prefix) || str_contains($prefix, '%')) {
                return true;
            }
            $prefix = trim($prefix, '/');
            if ('' === $prefix || str_starts_with($node['path'].'/', '/'.$prefix.'/')) {
                return true;
            }
        }

        return false;
    }
}
