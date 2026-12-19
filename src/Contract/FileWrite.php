<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * One syntax-verified file rewrite inside a PatchPlan, bound to its pre-edit SHA-256.
 */
final readonly class FileWrite
{
    /** @param list<array<string, mixed>> $edits */
    public function __construct(
        public string $path,
        public string $layer,
        public string $beforeSha256,
        public string $afterContent,
        public array $edits = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'layer' => $this->layer,
            'before_sha256' => $this->beforeSha256,
            'after_sha256' => hash('sha256', $this->afterContent),
            'edits_count' => count($this->edits),
            'edits' => $this->edits,
        ];
    }
}
