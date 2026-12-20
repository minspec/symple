<?php

declare(strict_types=1);

namespace Minspec\Symple\Adapter\FileStore;

use Minspec\Symple\Contract\FileStore;
use Minspec\Symple\Preparation\ProjectPath;

/**
 * Production local-filesystem FileStore enforcing project-root containment,
 * symlink rejection, bounded reads, and atomic sibling temp-file writes.
 */
final class LocalFileSystemStore implements FileStore
{
    private const MAX_READ_BYTES = 16 * 1024 * 1024;
    private const MAX_LIST_FILES = 10000;

    private readonly string $canonicalRoot;

    public function __construct(string $root)
    {
        $resolved = realpath($root);
        if (false === $resolved || !is_dir($resolved)) {
            throw new \InvalidArgumentException('Workspace root does not exist or is not a directory: '.$root);
        }
        $this->canonicalRoot = rtrim($resolved, '/');
    }

    public function root(): string
    {
        return $this->canonicalRoot;
    }

    public function exists(string $relativePath): bool
    {
        try {
            $full = $this->resolveContainedPath($relativePath, allowMissingLeaf: true);
        } catch (\RuntimeException) {
            return false;
        }

        return file_exists($full) || is_link($full);
    }

    public function isFile(string $relativePath): bool
    {
        $full = $this->resolvePath($relativePath);
        if (is_link($full) || !is_file($full)) {
            return false;
        }
        $canonical = realpath($full);

        return false !== $canonical && str_starts_with($canonical, $this->canonicalRoot.'/');
    }

    public function isLink(string $relativePath): bool
    {
        return is_link($this->resolvePath($relativePath));
    }

    public function read(string $relativePath): string
    {
        $rel = ProjectPath::relative($relativePath);
        $full = $this->resolvePath($rel);
        if (is_link($full) || !is_file($full) || !is_readable($full)) {
            throw new \RuntimeException('File is missing, linked, or unreadable: '.$rel);
        }
        $canonical = realpath($full);
        if (false === $canonical || !str_starts_with($canonical, $this->canonicalRoot.'/')) {
            throw new \RuntimeException('File escapes project root: '.$rel);
        }
        $size = filesize($full);
        if (false === $size || $size > self::MAX_READ_BYTES) {
            throw new \RuntimeException('File exceeds bounded read size: '.$rel);
        }
        $bytes = file_get_contents($full);
        if (false === $bytes) {
            throw new \RuntimeException('Unable to read file: '.$rel);
        }

        return $bytes;
    }

    public function sha256(string $relativePath): string
    {
        return hash('sha256', $this->read($relativePath));
    }

    public function mode(string $relativePath): ?int
    {
        $rel = ProjectPath::relative($relativePath);
        $full = $this->resolveContainedPath($rel, allowMissingLeaf: false);
        if (is_link($full) || !is_file($full)) {
            return null;
        }
        clearstatcache(true, $full);
        $perms = fileperms($full);

        return false !== $perms ? ($perms & 07777) : null;
    }

    public function writeAtomic(string $relativePath, string $content, ?int $mode = null): void
    {
        $rel = ProjectPath::relative($relativePath);
        $full = $this->resolveContainedPath($rel, allowMissingLeaf: true);
        if (is_link($full) || (file_exists($full) && !is_file($full))) {
            throw new \RuntimeException('Refusing to overwrite symlink or non-regular file: '.$rel);
        }
        $dir = dirname($full);
        if (!is_dir($dir)) {
            $relDir = dirname($rel);
            if ('.' !== $relDir && '' !== $relDir) {
                $this->mkdir($relDir);
            }
        }
        $canonicalDir = realpath($dir);
        if (false === $canonicalDir || ($canonicalDir !== $this->canonicalRoot && !str_starts_with($canonicalDir, $this->canonicalRoot.'/'))) {
            throw new \RuntimeException('Target directory escapes project root: '.$rel);
        }

        $existingMode = null;
        if (file_exists($full) && is_file($full)) {
            clearstatcache(true, $full);
            $perms = fileperms($full);
            if (false !== $perms) {
                $existingMode = $perms & 07777;
            }
        }
        $isJournalFile = str_starts_with(basename($rel), '.refactor-journal-');

        $tmp = $dir.'/.symple-tmp-'.bin2hex(random_bytes(8));
        $handle = fopen($tmp, 'xb');
        if (false === $handle) {
            throw new \RuntimeException('Cannot create temporary staging file for: '.$rel);
        }
        try {
            // Restrict permissions BEFORE writing any bytes to disk:
            // - recovery journals are always owner-only (0600),
            // - explicit requested mode (e.g. recreating a deleted 0600 recovery target) is applied,
            // - existing target files retain their exact file mode (e.g. 0600 or 0755),
            // - other new files keep the umask-respecting mode created by fopen().
            if ($isJournalFile) {
                chmod($tmp, 0600);
            } elseif (null !== $mode) {
                chmod($tmp, $mode & 07777);
            } elseif (null !== $existingMode) {
                chmod($tmp, $existingMode);
            }
            if (fwrite($handle, $content) !== strlen($content) || !fflush($handle)) {
                throw new \RuntimeException('Failed to flush staged file for: '.$rel);
            }
            if (function_exists('fsync')) {
                @fsync($handle);
            }
            fclose($handle);
            $handle = null;
            if (!rename($tmp, $full)) {
                throw new \RuntimeException('Failed to atomically replace file: '.$rel);
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    public function rename(string $fromRelative, string $toRelative): void
    {
        $fromRel = ProjectPath::relative($fromRelative);
        $toRel = ProjectPath::relative($toRelative);
        $fromFull = $this->resolveContainedPath($fromRel, allowMissingLeaf: false);
        $toFull = $this->resolveContainedPath($toRel, allowMissingLeaf: true);

        if (is_link($fromFull) || !is_file($fromFull)) {
            throw new \RuntimeException('Rename source is missing or not a regular file: '.$fromRel);
        }
        $canonicalFrom = realpath($fromFull);
        if (false === $canonicalFrom || !str_starts_with($canonicalFrom, $this->canonicalRoot.'/')) {
            throw new \RuntimeException('Rename source escapes project root: '.$fromRel);
        }
        if (file_exists($toFull) || is_link($toFull)) {
            throw new \RuntimeException('Rename destination already exists: '.$toRel);
        }
        $dstDir = dirname($toRel);
        if ('.' !== $dstDir && '' !== $dstDir) {
            $this->mkdir($dstDir);
        }
        if (!rename($fromFull, $toFull)) {
            throw new \RuntimeException(sprintf('Failed to rename %s to %s.', $fromRel, $toRel));
        }
    }

    public function remove(string $relativePath): void
    {
        $rel = ProjectPath::relative($relativePath);
        $full = $this->resolveContainedPath($rel, allowMissingLeaf: true);
        if (!file_exists($full) && !is_link($full)) {
            return;
        }
        if (is_dir($full) && !is_link($full)) {
            throw new \RuntimeException('Refusing to unlink directory: '.$rel);
        }
        if (!is_link($full)) {
            $canonical = realpath($full);
            if (false === $canonical || !str_starts_with($canonical, $this->canonicalRoot.'/')) {
                throw new \RuntimeException('Refusing to remove file outside project root: '.$rel);
            }
        }
        if (!unlink($full)) {
            throw new \RuntimeException('Failed to remove file: '.$rel);
        }
    }

    public function mkdir(string $relativePath): void
    {
        $rel = ProjectPath::relative($relativePath);
        $parts = explode('/', $rel);
        $current = $this->canonicalRoot;
        foreach ($parts as $part) {
            $current .= '/'.$part;
            if (is_link($current)) {
                throw new \RuntimeException('Directory component is a symlink: '.$rel);
            }
            $isPrivate = '.refactor-journals' === $part;
            $mode = $isPrivate ? 0700 : 0755;
            if (!is_dir($current) && !mkdir($current, $mode) && !is_dir($current)) {
                throw new \RuntimeException('Failed to create directory: '.$rel);
            }
            if ($isPrivate) {
                @chmod($current, 0700);
            }
        }
    }

    /**
     * @param list<string> $directories
     *
     * @return list<string>
     */
    public function listFiles(array $directories, string $suffix): array
    {
        $found = [];
        foreach ($directories as $dir) {
            $normDir = '' === trim($dir) ? '' : ProjectPath::relative($dir, allowRoot: true);
            $base = '' === $normDir ? $this->canonicalRoot : $this->canonicalRoot.'/'.$normDir;
            if (!is_dir($base) || is_link($base)) {
                continue;
            }
            $canonicalBase = realpath($base);
            if (false === $canonicalBase || ($canonicalBase !== $this->canonicalRoot && !str_starts_with($canonicalBase, $this->canonicalRoot.'/'))) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($canonicalBase, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
            );
            foreach ($iterator as $entry) {
                if (count($found) >= self::MAX_LIST_FILES) {
                    break 2;
                }
                if (!$entry instanceof \SplFileInfo || $entry->isLink() || !$entry->isFile()) {
                    continue;
                }
                $pathname = $entry->getPathname();
                if ('' !== $suffix && !str_ends_with($pathname, $suffix)) {
                    continue;
                }
                $canonical = realpath($pathname);
                if (false === $canonical || !str_starts_with($canonical, $this->canonicalRoot.'/')) {
                    continue;
                }
                $rel = str_replace('\\', '/', substr($canonical, strlen($this->canonicalRoot) + 1));
                $found[$rel] = true;
            }
        }
        $paths = array_keys($found);
        sort($paths, SORT_STRING);

        return $paths;
    }

    private function resolvePath(string $relativePath): string
    {
        $rel = ProjectPath::relative($relativePath);

        return $this->canonicalRoot.'/'.$rel;
    }

    /**
     * Resolve a project-relative path while rejecting any symlink ancestor directory
     * so writes, renames, removes, and existence probes can never escape the project root.
     */
    private function resolveContainedPath(string $relativePath, bool $allowMissingLeaf): string
    {
        $rel = ProjectPath::relative($relativePath);
        $parts = explode('/', $rel);
        $leafIdx = count($parts) - 1;
        $current = $this->canonicalRoot;

        foreach ($parts as $idx => $part) {
            $current .= '/'.$part;
            if ($idx < $leafIdx) {
                if (is_link($current)) {
                    throw new \RuntimeException('Refusing to traverse symlink ancestor directory: '.$rel);
                }
                if (file_exists($current)) {
                    $resolved = realpath($current);
                    if (false === $resolved || !str_starts_with($resolved, $this->canonicalRoot.'/')) {
                        throw new \RuntimeException('Ancestor directory escapes project root: '.$rel);
                    }
                }
            } elseif (!$allowMissingLeaf && !file_exists($current) && !is_link($current)) {
                throw new \RuntimeException('Target path does not exist: '.$rel);
            }
        }

        return $current;
    }
}
