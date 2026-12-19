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
use Minspec\Symple\Preparation\PreparationSnapshot;

/**
 * FactSource adapter for the Compiled plane: reads freshness-verified prepared
 * container, router, event, and Messenger facts without executing application PHP.
 */
final class CompiledContainerFactSource implements FactSource
{
    public function name(): string
    {
        return 'compiled_container';
    }

    public function plane(): Plane
    {
        return Plane::Compiled;
    }

    public function observe(WorkspaceContext $context): Observation
    {
        if (!$context->budget->consume(1)) {
            return new Observation(
                source: $this->name(),
                plane: Plane::Compiled,
                completeness: Completeness::Unavailable,
                freshnessToken: 'budget-exhausted',
                blindSpots: [
                    new BlindSpot($this->name(), Plane::Compiled, 'budget_exhausted', 'Budget exhausted before reading compiled container facts.'),
                ],
            );
        }

        $snapshot = new PreparationSnapshot();
        $readiness = $snapshot->readiness($context->root);
        $paths = PreparationSnapshot::pathsFor($context->stateDir);

        if (!$readiness['enabled'] || !$readiness['fresh'] || !$context->fileStore->isFile($paths['graph'])) {
            return new Observation(
                source: $this->name(),
                plane: Plane::Compiled,
                completeness: Completeness::Unavailable,
                freshnessToken: 'unprepared',
                blindSpots: [
                    new BlindSpot(
                        source: $this->name(),
                        plane: Plane::Compiled,
                        kind: 'preparation_unavailable',
                        reason: (string) ($readiness['summary'] ?? 'Prepared Symfony facts are missing or stale.'),
                        location: $paths['graph'],
                    ),
                ],
            );
        }

        try {
            $raw = $context->fileStore->read($paths['graph']);
            $data = json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            return new Observation(
                source: $this->name(),
                plane: Plane::Compiled,
                completeness: Completeness::Unavailable,
                freshnessToken: 'corrupt',
                blindSpots: [
                    new BlindSpot($this->name(), Plane::Compiled, 'parse_error', 'Unable to decode prepared graph: '.$e->getMessage(), $paths['graph']),
                ],
            );
        }

        $nodes = [];
        foreach ((array) ($data['nodes'] ?? []) as $rawId => $node) {
            if (!is_array($node)) {
                continue;
            }
            $id = NodeId::normalize((string) ($node['id'] ?? $rawId));
            $node['id'] = $id;
            $nodes[$id] = $node;
        }

        $facts = [];
        foreach ((array) ($data['edges'] ?? []) as $edge) {
            if (!is_array($edge)) {
                continue;
            }
            $sub = NodeId::normalize((string) ($edge['from'] ?? ''));
            $rel = (string) ($edge['kind'] ?? '');
            $obj = NodeId::normalize((string) ($edge['to'] ?? ''));
            if ('' === $sub || '' === $rel || '' === $obj) {
                continue;
            }
            $facts[] = new Fact(
                subject: $sub,
                relation: $rel,
                object: $obj,
                plane: Plane::Compiled,
                certainty: Certainty::Proven,
                source: $this->name(),
                evidence: is_array($edge['meta'] ?? null) ? $edge['meta'] : [],
            );
        }

        $blindSpots = [];
        foreach ((array) ($data['incomplete_files'] ?? []) as $inc) {
            if (!is_array($inc)) {
                continue;
            }
            $blindSpots[] = new BlindSpot(
                source: $this->name(),
                plane: Plane::Compiled,
                kind: 'parse_incomplete',
                reason: (string) ($inc['reason'] ?? 'File could not be parsed during preparation.'),
                location: (string) ($inc['file'] ?? ''),
            );
        }
        foreach ((array) ($data['dynamic_edges'] ?? []) as $dyn) {
            if (!is_array($dyn)) {
                continue;
            }
            $blindSpots[] = new BlindSpot(
                source: $this->name(),
                plane: Plane::Compiled,
                kind: 'dynamic_reference',
                reason: sprintf('Dynamic %s expression recorded in compiled graph.', (string) ($dyn['kind'] ?? 'edge')),
                location: sprintf('%s:%d', (string) ($dyn['file'] ?? ''), (int) ($dyn['line'] ?? 0)),
                meta: $dyn,
            );
        }

        $completeness = (true === ($data['graph_complete'] ?? true)) ? Completeness::Complete : Completeness::Partial;

        return new Observation(
            source: $this->name(),
            plane: Plane::Compiled,
            completeness: $completeness,
            freshnessToken: (string) ($readiness['generation'] ?? hash('sha256', $raw)),
            nodes: $nodes,
            facts: $facts,
            blindSpots: $blindSpots,
            meta: ['preparation_id' => $readiness['preparation_id'] ?? null],
        );
    }
}
