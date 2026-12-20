<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * One typed claim about the application, stamped with truth plane, certainty, and provenance.
 */
final readonly class Fact
{
    /** @param array<string, mixed> $evidence */
    public function __construct(
        public string $subject,
        public string $relation,
        public string $object,
        public Plane $plane,
        public Certainty $certainty,
        public string $source,
        public array $evidence = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'subject' => $this->subject,
            'relation' => $this->relation,
            'object' => $this->object,
            'plane' => $this->plane->value,
            'certainty' => $this->certainty->value,
            'source' => $this->source,
            'evidence' => $this->evidence,
        ];
    }
}
