<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * Explicit record of what a source, observer, or planner could not observe or prove.
 */
final readonly class BlindSpot
{
    /** @param array<string, mixed> $meta */
    public function __construct(
        public string $source,
        public Plane $plane,
        public string $kind,
        public string $reason,
        public ?string $location = null,
        public array $meta = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'plane' => $this->plane->value,
            'kind' => $this->kind,
            'reason' => $this->reason,
            'location' => $this->location,
            'meta' => $this->meta,
        ];
    }
}
