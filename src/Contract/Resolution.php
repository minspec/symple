<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * Explicit node resolution result that never silently tie-breaks ambiguous bare names.
 */
final readonly class Resolution
{
    public const STATUS_RESOLVED = 'resolved';
    public const STATUS_AMBIGUOUS = 'ambiguous';
    public const STATUS_NOT_FOUND = 'not_found';

    /**
     * @param array<string, mixed>|null          $node
     * @param list<array<string, mixed>|string>  $candidates
     */
    public function __construct(
        public string $status,
        public string $query,
        public ?string $resolvedId,
        public ?array $node,
        public array $candidates = [],
    ) {
    }

    /** @param array<string, mixed> $node */
    public static function resolved(string $query, string $id, array $node): self
    {
        return new self(self::STATUS_RESOLVED, $query, $id, $node, [$id]);
    }

    /** @param list<array<string, mixed>|string> $candidates */
    public static function ambiguous(string $query, array $candidates): self
    {
        return new self(self::STATUS_AMBIGUOUS, $query, null, null, $candidates);
    }

    public static function notFound(string $query): self
    {
        return new self(self::STATUS_NOT_FOUND, $query, null, null, []);
    }

    public function isResolved(): bool
    {
        return self::STATUS_RESOLVED === $this->status;
    }

    public function isAmbiguous(): bool
    {
        return self::STATUS_AMBIGUOUS === $this->status;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'query' => $this->query,
            'resolved_id' => $this->resolvedId,
            'node' => $this->node,
            'candidates' => $this->candidates,
        ];
    }
}
