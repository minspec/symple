<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

use Minspec\Symple\Preparation\ProjectPath;

/**
 * Unified read facade supplied to every FactSource and EditPlanner, keeping
 * unsaved in-memory buffers, disk access, budget, and project trust in one place.
 */
final class WorkspaceContext
{
    /** @var array<string, string> */
    public readonly array $buffers;

    /** @param array<string, string> $buffers */
    public function __construct(
        public readonly string $root,
        public readonly string $stateDir,
        public readonly FileStore $fileStore,
        public readonly Budget $budget,
        array $buffers = [],
        public readonly bool $trustProjectCode = false,
    ) {
        $normalized = [];
        foreach ($buffers as $path => $content) {
            $rel = ProjectPath::relative((string) $path);
            $normalized[$rel] = $content;
        }
        ksort($normalized, SORT_STRING);
        $this->buffers = $normalized;
    }

    public function hasBuffer(string $relativePath): bool
    {
        return array_key_exists($this->normalize($relativePath), $this->buffers);
    }

    public function planeFor(string $relativePath): Plane
    {
        return $this->hasBuffer($relativePath) ? Plane::Buffer : Plane::Disk;
    }

    public function readFile(string $relativePath): ?string
    {
        $rel = $this->normalize($relativePath);
        if (array_key_exists($rel, $this->buffers)) {
            return $this->buffers[$rel];
        }
        if (!$this->fileStore->isFile($rel) || $this->fileStore->isLink($rel)) {
            return null;
        }

        return $this->fileStore->read($rel);
    }

    /**
     * Union of disk files and matching in-memory buffered paths, stamped with Plane.
     *
     * @param list<string> $directories
     *
     * @return array<string, Plane>
     */
    public function listFiles(array $directories, string $suffix): array
    {
        $result = [];
        foreach ($this->fileStore->listFiles($directories, $suffix) as $rel) {
            $result[$rel] = array_key_exists($rel, $this->buffers) ? Plane::Buffer : Plane::Disk;
        }
        foreach (array_keys($this->buffers) as $rel) {
            if (!str_ends_with($rel, $suffix)) {
                continue;
            }
            foreach ($directories as $dir) {
                $normDir = '' === trim($dir) ? '' : ProjectPath::relative($dir, allowRoot: true);
                if ('' === $normDir || str_starts_with($rel, $normDir.'/') || $rel === $normDir) {
                    $result[$rel] = Plane::Buffer;
                    break;
                }
            }
        }
        ksort($result, SORT_STRING);

        return $result;
    }

    /** @return list<string> */
    public function bufferedPaths(): array
    {
        return array_keys($this->buffers);
    }

    private function normalize(string $relativePath): string
    {
        return ProjectPath::relative($relativePath);
    }
}
