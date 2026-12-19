<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * Everything one FactSource observed—and could not observe—at one freshness stamp.
 */
final readonly class Observation
{
    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param list<Fact>                          $facts
     * @param list<BlindSpot>                     $blindSpots
     * @param array<string, mixed>                $meta
     */
    public function __construct(
        public string $source,
        public Plane $plane,
        public Completeness $completeness,
        public string $freshnessToken,
        public array $nodes = [],
        public array $facts = [],
        public array $blindSpots = [],
        public array $meta = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'plane' => $this->plane->value,
            'completeness' => $this->completeness->value,
            'freshness_token' => $this->freshnessToken,
            'nodes_count' => count($this->nodes),
            'facts_count' => count($this->facts),
            'blind_spots' => array_map(static fn (BlindSpot $b): array => $b->toArray(), $this->blindSpots),
            'meta' => $this->meta,
        ];
    }
}
