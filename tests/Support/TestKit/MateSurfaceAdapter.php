<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Support\TestKit;

use Minspec\Symple\Mate\Capabilities;
use Minspec\Symple\Operations;
use Symfony\AI\Mate\Encoding\ResponseEncoder;

final class MateSurfaceAdapter implements SurfaceAdapter
{
    private readonly Capabilities $capabilities;

    public function __construct(Operations $operations, string $projectRoot)
    {
        $this->capabilities = new Capabilities($operations, $projectRoot);
    }

    public function name(): string
    {
        return 'mate';
    }

    public function graphNode(string $query, bool $includeDocs = false): array
    {
        $raw = $this->capabilities->graph(action: 'node', query: $query, includeDocs: $includeDocs);
        $decoded = ResponseEncoder::decode($raw);

        /** @var array<string, mixed> $untrusted */
        $untrusted = $decoded['untrusted_data'];

        return $untrusted;
    }

    public function intel(string $action, ?string $query = null, ?string $buffersJson = null): array
    {
        $raw = $this->capabilities->intel(action: $action, query: $query ?? '', buffers: $buffersJson ?? '');
        $decoded = ResponseEncoder::decode($raw);

        /** @var array<string, mixed> $untrusted */
        $untrusted = $decoded['untrusted_data'];

        return $untrusted;
    }
}
