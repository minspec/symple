<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Support;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\Contract\FileStore;

/**
 * Deterministic fault-injecting FileStore decorator for transactional rollback
 * and recovery testing (single faults, double faults, and mid-recovery faults).
 */
final class FaultInjectingFileStore implements FileStore
{
    private int $writeCallIndex = 0;
    private int $removeCallIndex = 0;

    /** @var array<string, int> */
    private array $writePathCounts = [];

    /** @var array<string, int> */
    private array $renamePathCounts = [];

    /** @var array<int, string> */
    private array $writeCallFaults = [];

    /** @var array<string, array<int, string>> */
    private array $writePathFaults = [];

    /** @var array<string, array<int, string>> */
    private array $renamePathFaults = [];

    /** @var array<int, string> */
    private array $removeCallFaults = [];

    /** @var list<array{op: string, path: string, to?: string, faulted: bool}> */
    private array $operations = [];

    public function __construct(private readonly FileStore $inner)
    {
    }

    public static function forRoot(string $root): self
    {
        return new self(new LocalFileSystemStore($root));
    }

    public function failWriteOnCall(int $callIndex, string $message = 'Injected writeAtomic fault.'): self
    {
        $this->writeCallFaults[$callIndex] = $message;

        return $this;
    }

    public function failWriteOnPath(string $relativePath, int $occurrence = 1, string $message = 'Injected writeAtomic path fault.'): self
    {
        $this->writePathFaults[$this->normalizePath($relativePath)][$occurrence] = $message;

        return $this;
    }

    public function failRenameOnPath(string $fromRelative, int $occurrence = 1, string $message = 'Injected rename path fault.'): self
    {
        $this->renamePathFaults[$this->normalizePath($fromRelative)][$occurrence] = $message;

        return $this;
    }

    public function failRemoveOnCall(int $callIndex, string $message = 'Injected remove fault.'): self
    {
        $this->removeCallFaults[$callIndex] = $message;

        return $this;
    }

    public function clearFaults(): void
    {
        $this->writeCallFaults = [];
        $this->writePathFaults = [];
        $this->renamePathFaults = [];
        $this->removeCallFaults = [];
    }

    public function resetCounters(): void
    {
        $this->writeCallIndex = 0;
        $this->removeCallIndex = 0;
        $this->writePathCounts = [];
        $this->renamePathCounts = [];
    }

    public function writeCountForPath(string $relativePath): int
    {
        return $this->writePathCounts[$this->normalizePath($relativePath)] ?? 0;
    }

    /** @return list<array{op: string, path: string, to?: string, faulted: bool}> */
    public function recordedOperations(): array
    {
        return $this->operations;
    }

    public function root(): string
    {
        return $this->inner->root();
    }

    public function exists(string $relativePath): bool
    {
        return $this->inner->exists($relativePath);
    }

    public function isFile(string $relativePath): bool
    {
        return $this->inner->isFile($relativePath);
    }

    public function isLink(string $relativePath): bool
    {
        return $this->inner->isLink($relativePath);
    }

    public function read(string $relativePath): string
    {
        return $this->inner->read($relativePath);
    }

    public function sha256(string $relativePath): string
    {
        return $this->inner->sha256($relativePath);
    }

    public function mode(string $relativePath): ?int
    {
        return $this->inner->mode($relativePath);
    }

    public function writeAtomic(string $relativePath, string $content, ?int $mode = null): void
    {
        $normalized = $this->normalizePath($relativePath);
        ++$this->writeCallIndex;
        $occurrence = ($this->writePathCounts[$normalized] ?? 0) + 1;
        $this->writePathCounts[$normalized] = $occurrence;

        if (isset($this->writeCallFaults[$this->writeCallIndex])) {
            $this->operations[] = ['op' => 'writeAtomic', 'path' => $normalized, 'faulted' => true];
            throw new \RuntimeException($this->writeCallFaults[$this->writeCallIndex]);
        }
        if (isset($this->writePathFaults[$normalized][$occurrence])) {
            $this->operations[] = ['op' => 'writeAtomic', 'path' => $normalized, 'faulted' => true];
            throw new \RuntimeException($this->writePathFaults[$normalized][$occurrence]);
        }

        $this->inner->writeAtomic($relativePath, $content, $mode);
        $this->operations[] = ['op' => 'writeAtomic', 'path' => $normalized, 'faulted' => false];
    }

    public function rename(string $fromRelative, string $toRelative): void
    {
        $normalizedFrom = $this->normalizePath($fromRelative);
        $normalizedTo = $this->normalizePath($toRelative);
        $occurrence = ($this->renamePathCounts[$normalizedFrom] ?? 0) + 1;
        $this->renamePathCounts[$normalizedFrom] = $occurrence;

        if (isset($this->renamePathFaults[$normalizedFrom][$occurrence])) {
            $this->operations[] = ['op' => 'rename', 'path' => $normalizedFrom, 'to' => $normalizedTo, 'faulted' => true];
            throw new \RuntimeException($this->renamePathFaults[$normalizedFrom][$occurrence]);
        }

        $this->inner->rename($fromRelative, $toRelative);
        $this->operations[] = ['op' => 'rename', 'path' => $normalizedFrom, 'to' => $normalizedTo, 'faulted' => false];
    }

    public function remove(string $relativePath): void
    {
        $normalized = $this->normalizePath($relativePath);
        ++$this->removeCallIndex;

        if (isset($this->removeCallFaults[$this->removeCallIndex])) {
            $this->operations[] = ['op' => 'remove', 'path' => $normalized, 'faulted' => true];
            throw new \RuntimeException($this->removeCallFaults[$this->removeCallIndex]);
        }

        $this->inner->remove($relativePath);
        $this->operations[] = ['op' => 'remove', 'path' => $normalized, 'faulted' => false];
    }

    public function mkdir(string $relativePath): void
    {
        $this->inner->mkdir($relativePath);
    }

    public function listFiles(array $directories, string $suffix): array
    {
        return $this->inner->listFiles($directories, $suffix);
    }

    private function normalizePath(string $path): string
    {
        $normalized = str_replace('\\', '/', trim($path));
        while (str_starts_with($normalized, './')) {
            $normalized = substr($normalized, 2);
        }

        return ltrim($normalized, '/');
    }
}
