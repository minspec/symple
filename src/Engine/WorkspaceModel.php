<?php

declare(strict_types=1);

namespace Minspec\Symple\Engine;

use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Fact;
use Minspec\Symple\Contract\FactSource;
use Minspec\Symple\Contract\NodeId;
use Minspec\Symple\Contract\Observation;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\Resolution;
use Minspec\Symple\Contract\WorkspaceContext;

/**
 * Concrete multi-plane composer at the center of Symple's hexagon.
 *
 * Composes Observations from any set of FactSources without erasing truth planes,
 * exposing per-plane views, an effective Disk+Buffer overlay, fail-closed node
 * disambiguation, protocol-mediated impact traversal, and propagated blind spots.
 */
final class WorkspaceModel
{
    /** @var list<Observation> */
    private array $observations = [];

    /** @var array<string, array<string, array<string, mixed>>> plane => (canonicalId => node) */
    private array $nodesByPlane = [];

    /** @var array<string, list<Fact>> plane => list<Fact> */
    private array $factsByPlane = [];

    /** @var list<BlindSpot> */
    private array $blindSpots = [];

    private Completeness $completeness = Completeness::Complete;

    /** @var array<string, bool> */
    private readonly array $bufferedFiles;

    /**
     * @param list<Observation> $observations
     */
    private function __construct(
        private readonly WorkspaceContext $context,
        array $observations,
    ) {
        $this->bufferedFiles = array_fill_keys($context->bufferedPaths(), true);

        foreach ($observations as $obs) {
            $this->observations[] = $obs;
            $this->completeness = Completeness::worst($this->completeness, $obs->completeness);

            foreach ($obs->blindSpots as $spot) {
                $this->blindSpots[] = $spot;
            }

            $planeKey = $obs->plane->value;
            foreach ($obs->nodes as $rawId => $node) {
                $id = NodeId::normalize((string) ($node['id'] ?? $rawId));
                $node['id'] = $id;
                $this->mergeNode($planeKey, $id, $node);
            }

            // Sources observing Disk alongside unsaved Buffers may also emit plane-tagged nodes in meta['plane_nodes'].
            $planeNodes = $obs->meta['plane_nodes'] ?? null;
            if (is_array($planeNodes)) {
                foreach ($planeNodes as $extraPlaneKey => $extraNodes) {
                    if (!is_string($extraPlaneKey) || !is_array($extraNodes) || null === Plane::tryFrom($extraPlaneKey)) {
                        continue;
                    }
                    foreach ($extraNodes as $rawId => $node) {
                        if (!is_array($node)) {
                            continue;
                        }
                        $id = NodeId::normalize((string) ($node['id'] ?? $rawId));
                        $node['id'] = $id;
                        $this->mergeNode($extraPlaneKey, $id, $node);
                    }
                }
            }

            foreach ($obs->facts as $fact) {
                $fp = $fact->plane->value;
                $this->factsByPlane[$fp][] = $fact;
                if (!isset($this->nodesByPlane[$fp])) {
                    $this->nodesByPlane[$fp] = [];
                }
            }
        }
    }

    /** @param iterable<FactSource> $sources */
    public static function compose(WorkspaceContext $context, iterable $sources): self
    {
        $observations = [];
        foreach ($sources as $source) {
            $observations[] = $source->observe($context);
        }

        return new self($context, $observations);
    }

    public function context(): WorkspaceContext
    {
        return $this->context;
    }

    /** @return list<Observation> */
    public function observations(): array
    {
        return $this->observations;
    }

    public function completeness(): Completeness
    {
        return $this->completeness;
    }

    /** @return list<BlindSpot> */
    public function blindSpots(): array
    {
        return $this->blindSpots;
    }

    /** @return list<Plane> */
    public function planes(): array
    {
        $seen = [];
        foreach ($this->observations as $obs) {
            if ([] !== $obs->nodes || [] !== $obs->facts) {
                $seen[$obs->plane->value] = $obs->plane;
            }
        }
        foreach ($this->nodesByPlane as $planeKey => $nodes) {
            if ([] !== $nodes) {
                $p = Plane::tryFrom($planeKey);
                if (null !== $p) {
                    $seen[$planeKey] = $p;
                }
            }
        }
        foreach ($this->factsByPlane as $planeKey => $facts) {
            if ([] !== $facts) {
                $p = Plane::tryFrom($planeKey);
                if (null !== $p) {
                    $seen[$planeKey] = $p;
                }
            }
        }

        return array_values($seen);
    }

    /** @return list<Fact> */
    public function facts(
        ?Plane $plane = null,
        ?string $subject = null,
        ?string $relation = null,
        ?string $object = null,
    ): array {
        $normSubject = null !== $subject ? NodeId::normalize($subject) : null;
        $normObject = null !== $object ? NodeId::normalize($object) : null;

        $lists = null !== $plane
            ? [$this->factsByPlane[$plane->value] ?? []]
            : array_values($this->factsByPlane);

        $out = [];
        foreach ($lists as $list) {
            foreach ($list as $fact) {
                if (null !== $normSubject && NodeId::normalize($fact->subject) !== $normSubject) {
                    continue;
                }
                if (null !== $relation && $fact->relation !== $relation) {
                    continue;
                }
                if (null !== $normObject && NodeId::normalize($fact->object) !== $normObject) {
                    continue;
                }
                $out[] = $fact;
            }
        }

        return $out;
    }

    /**
     * Effective facts: Buffer supersedes Disk on a per-buffered-file basis.
     * Compiled and Runtime planes are NOT silently merged into this view.
     *
     * @return list<Fact>
     */
    public function effectiveFacts(
        ?string $subject = null,
        ?string $relation = null,
        ?string $object = null,
    ): array {
        $normSubject = null !== $subject ? NodeId::normalize($subject) : null;
        $normObject = null !== $object ? NodeId::normalize($object) : null;

        $out = [];
        foreach ($this->factsByPlane[Plane::Disk->value] ?? [] as $fact) {
            $file = is_string($fact->evidence['file'] ?? null) ? $fact->evidence['file'] : null;
            if (null !== $file && isset($this->bufferedFiles[$file])) {
                continue;
            }
            if (null !== $normSubject && NodeId::normalize($fact->subject) !== $normSubject) {
                continue;
            }
            if (null !== $relation && $fact->relation !== $relation) {
                continue;
            }
            if (null !== $normObject && NodeId::normalize($fact->object) !== $normObject) {
                continue;
            }
            $out[] = $fact;
        }
        foreach ($this->factsByPlane[Plane::Buffer->value] ?? [] as $fact) {
            if (null !== $normSubject && NodeId::normalize($fact->subject) !== $normSubject) {
                continue;
            }
            if (null !== $relation && $fact->relation !== $relation) {
                continue;
            }
            if (null !== $normObject && NodeId::normalize($fact->object) !== $normObject) {
                continue;
            }
            $out[] = $fact;
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    public function nodes(?Plane $plane = null, ?string $kind = null): array
    {
        $normKind = null !== $kind ? strtolower(trim($kind)) : null;

        if (null !== $plane) {
            $map = $this->nodesByPlane[$plane->value] ?? [];
            if (null === $normKind || '' === $normKind) {
                return $map;
            }

            return array_filter($map, static fn (array $n): bool => ($n['kind'] ?? null) === $normKind);
        }

        // Merge across planes (Buffer > Disk > Compiled > Runtime) without erasing per-plane storage.
        $merged = [];
        foreach ([Plane::Runtime, Plane::Compiled, Plane::Disk, Plane::Buffer] as $p) {
            foreach ($this->nodesByPlane[$p->value] ?? [] as $id => $node) {
                if (null !== $normKind && '' !== $normKind && ($node['kind'] ?? null) !== $normKind) {
                    continue;
                }
                $merged[$id] = isset($merged[$id]) ? array_replace($merged[$id], $node) : $node;
            }
        }
        ksort($merged, SORT_STRING);

        return $merged;
    }

    /**
     * Effective nodes: Disk nodes not declared by a buffered file, overlaid by Buffer nodes.
     *
     * @return array<string, array<string, mixed>>
     */
    public function effectiveNodes(?string $kind = null): array
    {
        $normKind = null !== $kind ? strtolower(trim($kind)) : null;
        $out = [];

        foreach ($this->nodesByPlane[Plane::Disk->value] ?? [] as $id => $node) {
            $file = is_string($node['file'] ?? null) ? $node['file'] : null;
            if (null !== $file && isset($this->bufferedFiles[$file])) {
                continue;
            }
            if (null !== $normKind && '' !== $normKind && ($node['kind'] ?? null) !== $normKind) {
                continue;
            }
            $out[$id] = $node;
        }
        foreach ($this->nodesByPlane[Plane::Buffer->value] ?? [] as $id => $node) {
            if (null !== $normKind && '' !== $normKind && ($node['kind'] ?? null) !== $normKind) {
                continue;
            }
            $out[$id] = isset($out[$id]) ? array_replace($out[$id], $node) : $node;
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /** @return array<string, mixed>|null */
    public function nodeOnPlane(string $id, Plane $plane): ?array
    {
        $normalized = NodeId::normalize($id);

        return $this->nodesByPlane[$plane->value][$normalized] ?? null;
    }

    /**
     * Strict, fail-closed node resolution: NEVER silently tie-breaks ambiguous bare names.
     */
    public function resolve(string $query, ?string $kind = null, ?Plane $plane = null): Resolution
    {
        return $this->resolveIn($this->nodes($plane), $query, $kind);
    }

    public function resolveEffective(string $query): Resolution
    {
        return $this->resolveIn($this->effectiveNodes(), $query, null);
    }

    /** @param array<string, array<string, mixed>> $pool */
    private function resolveIn(array $pool, string $query, ?string $kind): Resolution
    {
        $trimmed = trim($query);
        if ('' === $trimmed) {
            return Resolution::notFound($query);
        }

        $normKind = null !== $kind && '' !== trim($kind) ? strtolower(trim($kind)) : null;

        // 1. Exact canonical node ID match.
        $normalizedQuery = NodeId::normalize($trimmed);
        if (isset($pool[$normalizedQuery])) {
            $node = $pool[$normalizedQuery];
            if (null === $normKind || ($node['kind'] ?? null) === $normKind) {
                return Resolution::resolved($trimmed, $normalizedQuery, $node);
            }
        }
        $lowerQuery = strtolower($normalizedQuery);
        foreach ($pool as $id => $node) {
            if (strtolower($id) === $lowerQuery && (null === $normKind || ($node['kind'] ?? null) === $normKind)) {
                return Resolution::resolved($trimmed, $id, $node);
            }
        }

        // 2. Explicit kind disambiguator: "<kind>:<bare>"
        $bare = ltrim($trimmed, '\\');
        if (null !== $normKind) {
            $prefixed = NodeId::canonical($normKind, $bare);
            if (isset($pool[$prefixed])) {
                return Resolution::resolved($trimmed, $prefixed, $pool[$prefixed]);
            }
            $lowerPrefixed = strtolower($prefixed);
            foreach ($pool as $id => $node) {
                if (strtolower($id) === $lowerPrefixed) {
                    return Resolution::resolved($trimmed, $id, $node);
                }
            }
        }

        // 3. Bare name / class match across all candidate nodes — fail closed on >= 2 matches!
        $lowerBare = strtolower($bare);
        $candidates = [];
        foreach ($pool as $id => $node) {
            if (null !== $normKind && ($node['kind'] ?? null) !== $normKind) {
                continue;
            }
            $name = ltrim((string) ($node['name'] ?? ''), '\\');
            $cls = is_string($node['class'] ?? null) ? ltrim($node['class'], '\\') : null;
            if (strtolower($name) === $lowerBare || (null !== $cls && strtolower($cls) === $lowerBare)) {
                $candidates[$id] = $node;
            }
        }

        if ([] === $candidates) {
            return Resolution::notFound($trimmed);
        }
        if (1 === count($candidates)) {
            $id = array_key_first($candidates);

            return Resolution::resolved($trimmed, $id, $candidates[$id]);
        }

        ksort($candidates, SORT_STRING);

        return Resolution::ambiguous($trimmed, array_keys($candidates));
    }

    /**
     * Incoming blast-radius traversal including protocol-mediated indirect wiring:
     * `handler --handles_protocol--> protocol:X <--uses_protocol-- caller`.
     *
     * @return array{root: array<string, mixed>|null, nodes: array<string, array<string, mixed>>, facts: list<array<string, mixed>>, blind_spots: list<array<string, mixed>>}
     */
    public function impact(string $targetId, int $maxDepth = 3, bool $effective = true): array
    {
        $maxDepth = clamp($maxDepth, 1, 6);
        $rootId = NodeId::normalize($targetId);
        $pool = $effective ? $this->effectiveNodes() : $this->nodes();
        $facts = $effective ? $this->effectiveFacts() : $this->facts();

        $inAdj = [];
        $handlesProtocolOut = [];
        foreach ($facts as $fact) {
            $sub = NodeId::normalize($fact->subject);
            $obj = NodeId::normalize($fact->object);
            $inAdj[$obj][] = $fact;
            if ('handles_protocol' === $fact->relation) {
                $handlesProtocolOut[$sub][] = $fact;
            }
        }

        $visited = [$rootId => 0];
        $queue = [[$rootId, 0]];
        $collectedFacts = [];

        while ([] !== $queue) {
            [$current, $depth] = array_shift($queue);
            if ($depth >= $maxDepth) {
                continue;
            }

            // Follow incoming dependencies (callers depending on $current).
            foreach ($inAdj[$current] ?? [] as $fact) {
                $caller = NodeId::normalize($fact->subject);
                $collectedFacts[spl_object_id($fact)] = $fact->toArray();
                if (!isset($visited[$caller])) {
                    $visited[$caller] = $depth + 1;
                    $queue[] = [$caller, $depth + 1];
                }
            }

            // Bridge through ambient protocols handled by $current so callers emitting
            // `uses_protocol -> protocol:X` are reached even when they never name $current!
            foreach ($handlesProtocolOut[$current] ?? [] as $fact) {
                $protocolId = NodeId::normalize($fact->object);
                $collectedFacts[spl_object_id($fact)] = $fact->toArray();
                if (!isset($visited[$protocolId])) {
                    $visited[$protocolId] = $depth + 1;
                    $queue[] = [$protocolId, $depth + 1];
                }
            }
        }

        $resultNodes = [];
        foreach (array_keys($visited) as $id) {
            if (isset($pool[$id])) {
                $resultNodes[$id] = $pool[$id];
            } else {
                $parsed = NodeId::parse($id);
                $resultNodes[$id] = [
                    'id' => $id,
                    'kind' => $parsed['kind'] ?? 'unknown',
                    'name' => $parsed['name'] ?? $id,
                ];
            }
        }
        ksort($resultNodes, SORT_STRING);

        return [
            'root' => $resultNodes[$rootId] ?? null,
            'nodes' => $resultNodes,
            'facts' => array_values($collectedFacts),
            'blind_spots' => array_map(static fn (BlindSpot $b): array => $b->toArray(), $this->blindSpots),
        ];
    }

    /** @param array<string, mixed> $node */
    private function mergeNode(string $planeKey, string $id, array $node): void
    {
        if (!isset($this->nodesByPlane[$planeKey][$id])) {
            $this->nodesByPlane[$planeKey][$id] = $node;

            return;
        }
        $existing = $this->nodesByPlane[$planeKey][$id];
        foreach ($node as $key => $value) {
            if (null === $value || '' === $value || ([] === $value && isset($existing[$key]) && [] !== $existing[$key])) {
                continue;
            }
            $existing[$key] = $value;
        }
        $this->nodesByPlane[$planeKey][$id] = $existing;
    }
}
