<?php

declare(strict_types=1);

namespace Xormania\Website;

/**
 * Post-processes repository Markdown and rendered HTML for static documentation output:
 * makes wide tables/code blocks keyboard-scrollable and rewrites repository-relative links.
 */
final class DocMarkup
{
    public static function focusableScrolling(string $html): string
    {
        $html = str_replace('<pre>', '<pre tabindex="0">', $html);

        return str_replace(['<table>', '</table>'], ['<div class="recipe-doc-table" tabindex="0"><table>', '</table></div>'], $html);
    }

    /**
     * Strips leading YAML front matter (`---\n...\n---`) used in agent skill files.
     */
    public static function stripFrontMatter(string $markdown): string
    {
        $normalized = str_replace("\r\n", "\n", $markdown);
        if (!str_starts_with($normalized, "---\n")) {
            return $normalized;
        }
        $end = strpos($normalized, "\n---\n", 4);
        if (false === $end) {
            return $normalized;
        }

        return ltrim(substr($normalized, $end + 5), "\n");
    }

    /**
     * Rewrites relative `<a href>` links in rendered HTML.
     *
     * @param \Closure(string): string $url
     */
    public static function resolveHtmlLinks(string $html, string $dir, \Closure $url, ?string $repositoryBlobPrefix = null): string
    {
        return preg_replace_callback(
            '#<a\s+([^>]*?\b)href="([^"\#]+)(\#[^"]*)?"#i',
            static function (array $match) use ($dir, $url, $repositoryBlobPrefix): string {
                $path = self::linkPath(html_entity_decode($match[2], \ENT_QUOTES | \ENT_HTML5), $dir, $repositoryBlobPrefix);

                return null === $path
                    ? $match[0]
                    : \sprintf('<a %shref="%s%s"', $match[1], htmlspecialchars($url($path), \ENT_QUOTES), $match[3] ?? '');
            },
            $html,
        ) ?? $html;
    }

    /**
     * Rewrites relative `<img src>` attributes in rendered HTML.
     *
     * @param \Closure(string): string $url
     */
    public static function resolveHtmlImages(string $html, string $dir, \Closure $url): string
    {
        return preg_replace_callback(
            '#<img\s+([^>]*?\b)src="([^"\#]+)"#i',
            static function (array $match) use ($dir, $url): string {
                $path = self::linkPath(html_entity_decode($match[2], \ENT_QUOTES | \ENT_HTML5), $dir, null);

                return null === $path
                    ? $match[0]
                    : \sprintf('<img %ssrc="%s"', $match[1], htmlspecialchars($url($path), \ENT_QUOTES));
            },
            $html,
        ) ?? $html;
    }

    /**
     * Rewrites relative Markdown links outside fenced code blocks.
     *
     * @param \Closure(string): string $url
     */
    public static function resolveMarkdownLinks(string $markdown, string $dir, \Closure $url, ?string $repositoryBlobPrefix = null): string
    {
        $fence = null;
        $lines = [];
        foreach (explode("\n", $markdown) as $line) {
            if (preg_match('/^\h*(`{3,}|~{3,})/', $line, $marker)) {
                if (null === $fence) {
                    $fence = $marker[1];
                } elseif (str_starts_with(ltrim($line), $fence)) {
                    $fence = null;
                }
            } elseif (null === $fence) {
                $line = preg_replace_callback(
                    '/\]\(([^)\s#]+)(#[^)\s]*)?\)/',
                    static function (array $match) use ($dir, $url, $repositoryBlobPrefix): string {
                        $path = self::linkPath($match[1], $dir, $repositoryBlobPrefix);

                        return null === $path ? $match[0] : ']('.$url($path).($match[2] ?? '').')';
                    },
                    $line,
                ) ?? $line;
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    private static function linkPath(string $target, string $dir, ?string $repositoryBlobPrefix): ?string
    {
        if (null !== $repositoryBlobPrefix && str_starts_with($target, $repositoryBlobPrefix)) {
            $rest = substr($target, \strlen($repositoryBlobPrefix));
            if (preg_match('#^(?:main|\d+\.\d+\.\d+|[0-9a-fA-F]{40}|[0-9a-fA-F]{64})/(.+)$#', $rest, $match)) {
                $dir = '';
                $target = $match[1];
            } else {
                return null;
            }
        } elseif (preg_match('#^(?:[a-z][a-z0-9+.-]*:|/)#i', $target)) {
            return null;
        }

        return self::repositoryPath($dir, $target);
    }

    public static function repositoryPath(string $dir, string $relative): string
    {
        $parts = [];
        foreach (explode('/', $dir.'/'.$relative) as $part) {
            if ('..' === $part) {
                array_pop($parts);
            } elseif ('' !== $part && '.' !== $part) {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }
}
