<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * Complete dry-run plan emitted by an EditPlanner before PatchTransaction touches disk.
 */
final readonly class PatchPlan
{
    /**
     * @param list<FileWrite>            $writes
     * @param list<FileMove>             $moves
     * @param list<array<string, mixed>> $conflicts
     * @param list<BlindSpot>            $blindSpots
     */
    public function __construct(
        public EditIntent $intent,
        public array $writes = [],
        public array $moves = [],
        public array $conflicts = [],
        public array $blindSpots = [],
        public bool $verifiedSyntax = true,
    ) {
    }

    public function isClean(): bool
    {
        return [] === $this->conflicts && [] === $this->blindSpots && $this->verifiedSyntax;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'action' => $this->intent->action,
            'from' => $this->intent->from,
            'to' => $this->intent->to,
            'verified_syntax' => $this->verifiedSyntax,
            'clean' => $this->isClean(),
            'writes' => array_map(static fn (FileWrite $w): array => $w->toArray(), $this->writes),
            'moves' => array_map(static fn (FileMove $m): array => $m->toArray(), $this->moves),
            'conflicts' => $this->conflicts,
            'blind_spots' => array_map(static fn (BlindSpot $b): array => $b->toArray(), $this->blindSpots),
        ];
    }
}
