<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Support\TestKit;

/**
 * Port for executing Symple graph/intelligence operations through any public surface
 * (CLI, Mate, or direct PHP API) and receiving the normalized envelope.
 */
interface SurfaceAdapter
{
    public function name(): string;

    /** @return array<string, mixed> */
    public function graphNode(string $query, bool $includeDocs = false): array;

    /** @return array<string, mixed> */
    public function intel(string $action, ?string $query = null, ?string $buffersJson = null): array;
}
