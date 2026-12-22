<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Support;

/**
 * Self-cleaning temporary workspace builder for PHPUnit suites.
 *
 * Replaces duplicated tempdir setup, recursive deletion, filesystem snapshots,
 * and Composer metadata boilerplate without depending on symfony/filesystem.
 */
final class TempWorkspace
{
    public readonly string $base;
    public readonly string $root;

    private function __construct(string $base, string $root)
    {
        $this->base = $base;
        $this->root = $root;
    }

    public static function create(string $prefix = 'symple', string $subDir = 'app'): self
    {
        $base = sys_get_temp_dir().'/'.$prefix.'-'.bin2hex(random_bytes(8));
        $root = '' === $subDir ? $base : $base.'/'.$subDir;
        mkdir($root, 0777, true);

        return new self($base, $root);
    }

    public function path(string $relative): string
    {
        return $this->root.'/'.ltrim($relative, '/');
    }

    public function write(string $relative, string $content, ?int $mode = null): self
    {
        $abs = $this->path($relative);
        if (!is_dir(dirname($abs))) {
            mkdir(dirname($abs), 0777, true);
        }
        file_put_contents($abs, $content);
        if (null !== $mode) {
            chmod($abs, $mode);
        }

        return $this;
    }

    /** @param array<string, string> $files */
    public function writeFiles(array $files): self
    {
        foreach ($files as $relative => $content) {
            $this->write($relative, $content);
        }

        return $this;
    }

    /** @param array<string, mixed> $data */
    public function writeJson(string $relative, array $data): self
    {
        return $this->write(
            $relative,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
        );
    }

    /**
     * @param array<string, string>       $versions
     * @param list<array<string, mixed>>  $extraPackages
     */
    public function writeInstalledPackages(array $versions, array $extraPackages = [], string $vendorDir = 'vendor'): self
    {
        $packages = $extraPackages;
        foreach ($versions as $name => $version) {
            $packages[] = ['name' => $name, 'version' => $version];
        }

        return $this->writeJson($vendorDir.'/composer/installed.json', ['packages' => $packages]);
    }

    /** @return array<string, array<string, mixed>> */
    public function snapshot(?string $directory = null): array
    {
        $target = $directory ?? $this->base;
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($target, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            $path = substr($file->getPathname(), strlen($target) + 1);
            $files[$path] = $file->isLink()
                ? ['link' => readlink($file->getPathname())]
                : ($file->isDir() ? ['directory' => true] : ['sha256' => hash_file('sha256', $file->getPathname())]);
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    public function cleanup(): void
    {
        self::removePath($this->base);
    }

    public static function removePath(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @chmod($path, 0700);
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        @chmod($path, 0700);
        foreach (scandir($path) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            self::removePath($path.'/'.$entry);
        }
        @rmdir($path);
    }
}
