<?php

declare(strict_types=1);

namespace Xormania\Website;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Minifies and content-hashes static website assets at build time without Node.js or external tools.
 *
 * Stable social-preview assets (`og-image.jpg`) keep predictable URLs for social crawlers; page assets
 * (`site.css`, `site.js`, `hero.webp`, `logo.jpg`) receive 8-character SHA-256 content hashes for cache busting.
 */
final class WebsiteAssets
{
    /** Assets kept at stable unhashed filenames for external crawlers caching social preview URLs. */
    private const STABLE_FILES = ['og-image.jpg'];

    /**
     * Publishes optimized assets from $sourceDir into $targetDir and returns logical filename -> emitted filename.
     *
     * @param list<string> $skipFiles Logical filenames inlined directly into HTML instead of emitted separately.
     *
     * @return array<string, string>
     */
    public static function publish(string $sourceDir, string $targetDir, array $skipFiles = []): array
    {
        if (is_link($sourceDir)) {
            throw new \RuntimeException('Refusing symlink website assets directory: '.$sourceDir);
        }
        $sourceRoot = realpath($sourceDir);
        if (false === $sourceRoot || !is_dir($sourceRoot)) {
            throw new \RuntimeException('Unable to read website assets directory: '.$sourceDir);
        }

        $entries = scandir($sourceRoot);
        if (false === $entries) {
            throw new \RuntimeException('Unable to read website assets directory: '.$sourceRoot);
        }

        $regularFiles = [];
        $cssFiles = [];
        foreach ($entries as $name) {
            if ('.' === $name || '..' === $name || str_starts_with($name, '.') || in_array($name, $skipFiles, true)) {
                continue;
            }
            $path = $sourceRoot.\DIRECTORY_SEPARATOR.$name;
            if (is_link($path)) {
                throw new \RuntimeException('Refusing symlink in website assets directory: '.$name);
            }
            $resolved = realpath($path);
            if (false === $resolved || !str_starts_with($resolved, $sourceRoot.\DIRECTORY_SEPARATOR)) {
                throw new \RuntimeException('Refusing website asset outside source directory: '.$name);
            }
            $stat = lstat($path);
            if (false === $stat || 0100000 !== ($stat['mode'] & 0170000)) {
                throw new \RuntimeException('Refusing non-regular entry in website assets directory: '.$name);
            }
            if (str_ends_with($name, '.css')) {
                $cssFiles[] = $name;
            } else {
                $regularFiles[] = $name;
            }
        }

        $files = new Filesystem();
        $files->mkdir($targetDir);

        $map = [];
        foreach ($regularFiles as $name) {
            $content = $files->readFile($sourceRoot.\DIRECTORY_SEPARATOR.$name);
            if (str_ends_with($name, '.js')) {
                $content = self::minifyJs($content);
            }
            $emitted = in_array($name, self::STABLE_FILES, true) ? $name : self::hashedName($name, $content);
            $files->dumpFile($targetDir.'/'.$emitted, $content);
            $map[$name] = $emitted;
        }

        foreach ($cssFiles as $name) {
            $content = $files->readFile($sourceRoot.\DIRECTORY_SEPARATOR.$name);
            foreach ($map as $logical => $emitted) {
                $content = str_replace('url("./'.$logical.'")', 'url("./'.$emitted.'")', $content);
            }
            $minified = self::minifyCss($content);
            $emitted = self::hashedName($name, $minified);
            $files->dumpFile($targetDir.'/'.$emitted, $minified);
            $map[$name] = $emitted;
        }

        return $map;
    }

    /**
     * Returns minified CSS ready to inline into `<style>`, rewriting relative `./asset` URLs to `$assetUrlPrefix`.
     *
     * @param array<string, string> $assetMap
     */
    public static function inlineCss(string $cssPath, array $assetMap, string $assetUrlPrefix): string
    {
        $content = (new Filesystem())->readFile($cssPath);
        foreach ($assetMap as $logical => $emitted) {
            $content = str_replace('url("./'.$logical.'")', 'url("'.$assetUrlPrefix.$emitted.'")', $content);
        }
        $minified = trim(self::minifyCss($content));
        if (false !== stripos($minified, '</style')) {
            throw new \RuntimeException('Inlined CSS must not contain a closing </style tag.');
        }

        return $minified;
    }

    /**
     * Returns minified JavaScript ready to inline into `<script>`.
     */
    public static function inlineJs(string $jsPath): string
    {
        $minified = trim(self::minifyJs((new Filesystem())->readFile($jsPath)));
        if (false !== stripos($minified, '</script')) {
            throw new \RuntimeException('Inlined JS must not contain a closing </script tag.');
        }

        return $minified;
    }

    public static function minifyCss(string $css): string
    {
        $length = strlen($css);
        $out = '';
        $inString = null;
        $parenDepth = 0;

        for ($i = 0; $i < $length; ++$i) {
            $ch = $css[$i];
            $next = $i + 1 < $length ? $css[$i + 1] : '';

            if (null !== $inString) {
                $out .= $ch;
                if ('\\' === $ch && $i + 1 < $length) {
                    $out .= $css[++$i];
                } elseif ($ch === $inString) {
                    $inString = null;
                }
                continue;
            }

            if ('/' === $ch && '*' === $next) {
                $end = strpos($css, '*/', $i + 2);
                if (false === $end) {
                    break;
                }
                $i = $end + 1;
                continue;
            }

            if ('"' === $ch || "'" === $ch) {
                $inString = $ch;
                $out .= $ch;
                continue;
            }

            if ('(' === $ch) {
                ++$parenDepth;
                $out .= $ch;
                continue;
            }
            if (')' === $ch) {
                $parenDepth = max(0, $parenDepth - 1);
                $out .= $ch;
                continue;
            }

            if (ctype_space($ch)) {
                while ($i + 1 < $length && ctype_space($css[$i + 1])) {
                    ++$i;
                }
                $prev = '' !== $out ? $out[strlen($out) - 1] : '';
                $peek = $i + 1 < $length ? $css[$i + 1] : '';
                if (0 === $parenDepth && ('' === $prev || '' === $peek || str_contains('{};,>~', $prev) || str_contains('{};,>~', $peek))) {
                    continue;
                }
                if (':' === $prev && 0 === $parenDepth) {
                    continue;
                }
                if (',' === $prev || '(' === $prev || ')' === $peek) {
                    continue;
                }
                $out .= ' ';
                continue;
            }

            if (';' === $ch) {
                $j = $i + 1;
                while ($j < $length && ctype_space($css[$j])) {
                    ++$j;
                }
                if ($j < $length && '}' === $css[$j]) {
                    continue;
                }
            }

            $out .= $ch;
        }

        return trim($out)."\n";
    }

    public static function minifyJs(string $js): string
    {
        $length = strlen($js);
        $stripped = '';
        $inString = null;

        for ($i = 0; $i < $length; ++$i) {
            $ch = $js[$i];
            $next = $i + 1 < $length ? $js[$i + 1] : '';

            if (null !== $inString) {
                $stripped .= $ch;
                if ('\\' === $ch && $i + 1 < $length) {
                    $stripped .= $js[++$i];
                } elseif ($ch === $inString) {
                    $inString = null;
                }
                continue;
            }

            if ('"' === $ch || "'" === $ch || '`' === $ch) {
                $inString = $ch;
                $stripped .= $ch;
                continue;
            }

            if ('/' === $ch && '/' === $next) {
                $end = strpos($js, "\n", $i + 2);
                if (false === $end) {
                    break;
                }
                $stripped .= "\n";
                $i = $end;
                continue;
            }

            if ('/' === $ch && '*' === $next) {
                $end = strpos($js, '*/', $i + 2);
                if (false === $end) {
                    break;
                }
                $stripped .= ' ';
                $i = $end + 1;
                continue;
            }

            $stripped .= $ch;
        }

        $out = '';
        $inString = null;
        $len = strlen($stripped);
        for ($i = 0; $i < $len; ++$i) {
            $ch = $stripped[$i];

            if (null !== $inString) {
                $out .= $ch;
                if ('\\' === $ch && $i + 1 < $len) {
                    $out .= $stripped[++$i];
                } elseif ($ch === $inString) {
                    $inString = null;
                }
                continue;
            }

            if ('"' === $ch || "'" === $ch || '`' === $ch) {
                $inString = $ch;
                $out .= $ch;
                continue;
            }

            if (ctype_space($ch)) {
                $sawNewline = ("\n" === $ch || "\r" === $ch);
                while ($i + 1 < $len && ctype_space($stripped[$i + 1])) {
                    ++$i;
                    if ("\n" === $stripped[$i] || "\r" === $stripped[$i]) {
                        $sawNewline = true;
                    }
                }
                $prev = '' !== $out ? $out[strlen($out) - 1] : '';
                $peek = $i + 1 < $len ? $stripped[$i + 1] : '';
                if ('' === $prev || '' === $peek) {
                    continue;
                }
                $prevWord = self::isJsIdentChar($prev);
                $peekWord = self::isJsIdentChar($peek);
                if ($prevWord && $peekWord) {
                    $out .= ' ';
                } elseif (('+' === $prev && '+' === $peek) || ('-' === $prev && '-' === $peek)) {
                    $out .= ' ';
                } elseif ($sawNewline && !str_contains('{};,(:?=&|!+-[*<>', $prev) && !str_contains('});,:.?=&|!+-]*<>', $peek)) {
                    $out .= "\n";
                }
                continue;
            }

            $out .= $ch;
        }

        return trim($out)."\n";
    }

    private static function isJsIdentChar(string $ch): bool
    {
        return ctype_alnum($ch) || '_' === $ch || '$' === $ch;
    }

    private static function hashedName(string $name, string $content): string
    {
        $hash = substr(hash('sha256', $content), 0, 8);
        $dot = strrpos($name, '.');
        if (false === $dot) {
            return $name.'.'.$hash;
        }

        return substr($name, 0, $dot).'.'.$hash.substr($name, $dot);
    }
}
