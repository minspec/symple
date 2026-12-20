<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\Contract\FileStore;

/**
 * Deterministic fault-injecting FileStore decorator for transactional rollback
 * and recovery testing (single faults, double faults, and mid-recovery faults).
 */
final class FaultInjectingFileStore implements FileStore
{
    private int $writeCallIndex = 0;
    private int $renameCallIndex = 0;
    private int $removeCallIndex = 0;

    /** @var array<string, int> */
    private array $writePathCounts = [];

    /** @var array<string, int> */
    private array $renamePathCounts = [];

    /** @var array<string, int> */
    private array $removePathCounts = [];

    /** @var array<int, string> */
    private array $writeCallFaults = [];

    /** @var array<string, array<int, string>> */
    private array $writePathFaults = [];

    /** @var array<int, string> */
    private array $renameCallFaults = [];

    /** @var array<string, array<int, string>> */
    private array $renamePathFaults = [];

    /** @var array<int, string> */
    private array $removeCallFaults = [];

    /** @var array<string, array<int, string>> */
    private array $removePathFaults = [];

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
        $key = $this->normalizePath($relativePath);
        $this->writePathFaults[$key][$occurrence] = $message;

        return $this;
    }

    public function failRenameOnCall(int $callIndex, string $message = 'Injected rename fault.'): self
    {
        $this->renameCallFaults[$callIndex] = $message;

        return $this;
    }

    public function failRenameOnPath(string $fromRelative, int $occurrence = 1, string $message = 'Injected rename path fault.'): self
    {
        $key = $this->normalizePath($fromRelative);
        $this->renamePathFaults[$key][$occurrence] = $message;

        return $this;
    }

    public function failRemoveOnCall(int $callIndex, string $message = 'Injected remove fault.'): self
    {
        $this->removeCallFaults[$callIndex] = $message;

        return $this;
    }

    public function failRemoveOnPath(string $relativePath, int $occurrence = 1, string $message = 'Injected remove path fault.'): self
    {
        $key = $this->normalizePath($relativePath);
        $this->removePathFaults[$key][$occurrence] = $message;

        return $this;
    }

    public function clearFaults(): void
    {
        $this->writeCallFaults = [];
        $this->writePathFaults = [];
        $this->renameCallFaults = [];
        $this->renamePathFaults = [];
        $this->removeCallFaults = [];
        $this->removePathFaults = [];
    }

    public function resetCounters(): void
    {
        $this->writeCallIndex = 0;
        $this->renameCallIndex = 0;
        $this->removeCallIndex = 0;
        $this->writePathCounts = [];
        $this->renamePathCounts = [];
        $this->removePathCounts = [];
    }

    public function writeCount(): int
    {
        return $this->writeCallIndex;
    }

    public function writeCountForPath(string $relativePath): int
    {
        return $this->writePathCounts[$this->normalizePath($relativePath)] ?? 0;
    }

    public function renameCount(): int
    {
        return $this->renameCallIndex;
    }

    public function removeCount(): int
    {
        return $this->removeCallIndex;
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
            $message = $this->writeCallFaults[$this->writeCallIndex];
            $this->operations[] = ['op' => 'writeAtomic', 'path' => $normalized, 'faulted' => true];
            throw new \RuntimeException($message);
        }
        if (isset($this->writePathFaults[$normalized][$occurrence])) {
            $message = $this->writePathFaults[$normalized][$occurrence];
            $this->operations[] = ['op' => 'writeAtomic', 'path' => $normalized, 'faulted' => true];
            throw new \RuntimeException($message);
        }

        $this->inner->writeAtomic($relativePath, $content, $mode);
        $this->operations[] = ['op' => 'writeAtomic', 'path' => $normalized, 'faulted' => false];
    }

    public function rename(string $fromRelative, string $toRelative): void
    {
        $normalizedFrom = $this->normalizePath($fromRelative);
        $normalizedTo = $this->normalizePath($toRelative);
        ++$this->renameCallIndex;
        $occurrence = ($this->renamePathCounts[$normalizedFrom] ?? 0) + 1;
        $this->renamePathCounts[$normalizedFrom] = $occurrence;

        if (isset($this->renameCallFaults[$this->renameCallIndex])) {
            $message = $this->renameCallFaults[$this->renameCallIndex];
            $this->operations[] = ['op' => 'rename', 'path' => $normalizedFrom, 'to' => $normalizedTo, 'faulted' => true];
            throw new \RuntimeException($message);
        }
        if (isset($this->renamePathFaults[$normalizedFrom][$occurrence])) {
            $message = $this->renamePathFaults[$normalizedFrom][$occurrence];
            $this->operations[] = ['op' => 'rename', 'path' => $normalizedFrom, 'to' => $normalizedTo, 'faulted' => true];
            throw new \RuntimeException($message);
        }

        $this->inner->rename($fromRelative, $toRelative);
        $this->operations[] = ['op' => 'rename', 'path' => $normalizedFrom, 'to' => $normalizedTo, 'faulted' => false];
    }

    public function remove(string $relativePath): void
    {
        $normalized = $this->normalizePath($relativePath);
        ++$this->removeCallIndex;
        $occurrence = ($this->removePathCounts[$normalized] ?? 0) + 1;
        $this->removePathCounts[$normalized] = $occurrence;

        if (isset($this->removeCallFaults[$this->removeCallIndex])) {
            $message = $this->removeCallFaults[$this->removeCallIndex];
            $this->operations[] = ['op' => 'remove', 'path' => $normalized, 'faulted' => true];
            throw new \RuntimeException($message);
        }
        if (isset($this->removePathFaults[$normalized][$occurrence])) {
            $message = $this->removePathFaults[$normalized][$occurrence];
            $this->operations[] = ['op' => 'remove', 'path' => $normalized, 'faulted' => true];
            throw new \RuntimeException($message);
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
