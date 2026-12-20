<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * Output of one Observer running over a WorkspaceModel under a shared Budget.
 */
final readonly class Assessment
{
    /**
     * @param list<Finding>        $findings
     * @param list<BlindSpot>      $blindSpots
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public string $observer,
        public Completeness $completeness,
        public array $findings = [],
        public array $blindSpots = [],
        public array $meta = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'observer' => $this->observer,
            'completeness' => $this->completeness->value,
            'findings_count' => count($this->findings),
            'findings' => array_map(static fn (Finding $f): array => $f->toArray(), $this->findings),
            'blind_spots' => array_map(static fn (BlindSpot $b): array => $b->toArray(), $this->blindSpots),
            'meta' => $this->meta,
        ];
    }
}
