<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * Port 4: Perform bounded, project-relative file I/O so sources and transactions
 * remain cleanly testable and fault-injectable.
 */
interface FileStore
{
    public function root(): string;

    public function exists(string $relativePath): bool;

    public function isFile(string $relativePath): bool;

    public function isLink(string $relativePath): bool;

    public function read(string $relativePath): string;

    public function sha256(string $relativePath): string;

    /** Return POSIX permission bits (`& 07777`) for a regular file, or null when unavailable. */
    public function mode(string $relativePath): ?int;

    public function writeAtomic(string $relativePath, string $content, ?int $mode = null): void;

    public function rename(string $fromRelative, string $toRelative): void;

    public function remove(string $relativePath): void;

    public function mkdir(string $relativePath): void;

    /**
     * @param list<string> $directories
     *
     * @return list<string>
     */
    public function listFiles(array $directories, string $suffix): array;
}
