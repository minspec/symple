<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * One atomic file move inside a PatchPlan, bound to the source file's pre-move SHA-256.
 */
final readonly class FileMove
{
    public function __construct(
        public string $from,
        public string $to,
        public string $beforeSha256,
    ) {
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return [
            'from' => $this->from,
            'to' => $this->to,
            'before_sha256' => $this->beforeSha256,
        ];
    }
}
