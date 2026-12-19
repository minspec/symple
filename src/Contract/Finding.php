<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * One finding emitted by an Observer, tagged with truth plane, certainty, and provenance.
 */
final readonly class Finding
{
    /** @param array<string, mixed> $evidence */
    public function __construct(
        public string $category,
        public string $severity,
        public string $target,
        public Plane $plane,
        public Certainty $certainty,
        public string $source,
        public string $message,
        public array $evidence = [],
        public ?string $recommendedAction = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'category' => $this->category,
            'severity' => $this->severity,
            'target' => $this->target,
            'plane' => $this->plane->value,
            'certainty' => $this->certainty->value,
            'source' => $this->source,
            'message' => $this->message,
            'evidence' => $this->evidence,
            'recommended_action' => $this->recommendedAction,
        ];
    }
}
