<?php

declare(strict_types=1);

namespace Minspec\Symple;

use Minspec\Symple\Preparation\ProjectPath;

/**
 * Live CommonMark-aware Markdown AST engine for project documentation.
 *
 * Replaces regex/grep scanning of Markdown docs with structured document listing,
 * heading/section outlines, section-addressed reads and edits, link/anchor
 * verification, ranked non-regex search, and cross-layer semantic references.
 */
final class DocsIndex
{
    private const MAX_FILE_BYTES = 2 * 1024 * 1024;
    private const MAX_DOCS = 500;
    private const EXCLUDED_DIRS = [
        '.git',
        'vendor',
        'var',
        'node_modules',
        '.serena',
        '.phpunit.cache',
        'out',
        '_site',
    ];

    public function __construct(private readonly ProjectInspector $inspector = new ProjectInspector())
    {
    }

    /**
     * Unified dispatcher consumed by CLI (`symple docs`) and Mate (`symple_docs`).
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function query(string $directory, string $action = 'list', array $options = []): array
    {
        $root = $this->inspector->root($directory);
        $stateTop = $this->stateTopDirectory($root);
        $action = strtolower(trim($action));
        if ('' === $action) {
            $action = 'list';
        }
        $headingOption = trim((string) ($options['heading'] ?? ''));
        $queryOption = trim((string) ($options['query'] ?? ''));

        return match ($action) {
            'list' => $this->listDocs($root, $stateTop),
            'outline' => $this->outline($root, $stateTop, (string) ($options['path'] ?? '')),
            'section', 'read-section' => $this->readSection(
                $root,
                $stateTop,
                (string) ($options['path'] ?? ''),
                '' !== $headingOption ? $headingOption : $queryOption,
                !array_key_exists('include_subsections', $options) || true === $options['include_subsections'],
            ),
            'search' => $this->search(
                $root,
                $stateTop,
                $queryOption,
                (string) ($options['path'] ?? ''),
                (int) ($options['limit'] ?? 30),
            ),
            'links' => $this->checkLinks(
                $root,
                $stateTop,
                (string) ($options['path'] ?? ''),
                true === ($options['broken_only'] ?? false),
            ),
            'references' => $this->references(
                $root,
                $stateTop,
                '' !== $queryOption ? $queryOption : $headingOption,
                (int) ($options['limit'] ?? 50),
            ),
            'replace-section' => $this->replaceSection(
                $root,
                $stateTop,
                (string) ($options['path'] ?? ''),
                '' !== $headingOption ? $headingOption : $queryOption,
                (string) ($options['body'] ?? ''),
                true === ($options['include_subsections'] ?? false),
            ),
            'insert-section' => $this->insertSection(
                $root,
                $stateTop,
                (string) ($options['path'] ?? ''),
                (string) ($options['after'] ?? ''),
                '' !== $headingOption ? $headingOption : $queryOption,
                (string) ($options['body'] ?? ''),
                isset($options['level']) && '' !== $options['level'] && null !== $options['level'] ? (int) $options['level'] : null,
            ),
            default => throw new \InvalidArgumentException(
                'Unknown docs action. Use list, outline, section, search, links, references, replace-section, or insert-section.'
            ),
        };
    }

    /**
     * Find doc sections referencing any of the provided semantic node IDs or names.
     * Used by SymfonyGraph::query() for cross-layer impact analysis without invalidating PHP preparation.
     *
     * @param list<string> $targets
     *
     * @return list<array<string, mixed>>
     */
    public function referencesForTargets(string $root, array $targets, int $limit = 30): array
    {
        $stateTop = $this->stateTopDirectory($root);
        $tokensByTarget = [];
        foreach ($targets as $target) {
            $tokens = $this->semanticTokens($target);
            if ([] !== $tokens) {
                $tokensByTarget[$target] = $tokens;
            }
        }
        if ([] === $tokensByTarget) {
            return [];
        }

        $docs = $this->discoverDocPaths($root, $stateTop);
        $hits = [];
        foreach ($docs as $rel) {
            $parsed = $this->parseFile($root, $rel);
            if (null === $parsed) {
                continue;
            }
            foreach ($parsed['sections'] as $section) {
                $matchedTargets = [];
                $matchReasons = [];
                foreach ($tokensByTarget as $target => $tokens) {
                    $reason = $this->sectionMatchesTokens($section, $tokens);
                    if (null !== $reason) {
                        $matchedTargets[] = $target;
                        $matchReasons[$reason] = true;
                    }
                }
                if ([] === $matchedTargets) {
                    continue;
                }
                sort($matchedTargets, SORT_STRING);
                $reasons = array_keys($matchReasons);
                sort($reasons, SORT_STRING);
                $hits[] = [
                    'file' => $rel,
                    'slug' => $section['slug'],
                    'title' => $section['title'],
                    'heading_path' => $section['heading_path'],
                    'start_line' => $section['start_line'],
                    'end_line' => $section['end_line'],
                    'matched_targets' => $matchedTargets,
                    'match_kinds' => $reasons,
                ];
            }
        }
        usort($hits, static fn (array $a, array $b): int => [
            -count($a['matched_targets']),
            $a['file'],
            $a['start_line'],
        ] <=> [
            -count($b['matched_targets']),
            $b['file'],
            $b['start_line'],
        ]);

        return array_slice($hits, 0, max(1, min(200, $limit)));
    }

    /** @return array<string, mixed> */
    private function listDocs(string $root, string $stateTop): array
    {
        $paths = $this->discoverDocPaths($root, $stateTop);
        $documents = [];
        foreach ($paths as $rel) {
            $parsed = $this->parseFile($root, $rel);
            if (null === $parsed) {
                continue;
            }
            $documents[] = [
                'path' => $rel,
                'title' => $parsed['title'],
                'lines' => $parsed['line_count'],
                'section_count' => count($parsed['sections']),
                'link_count' => count($parsed['links']),
            ];
        }

        return [
            'status' => 'completed',
            'summary' => sprintf('Indexed %d Markdown documentation file(s).', count($documents)),
            'action' => 'list',
            'total' => count($documents),
            'documents' => $documents,
        ];
    }

    /** @return array<string, mixed> */
    private function outline(string $root, string $stateTop, string $path): array
    {
        $rel = $this->normalizeDocPath($root, $stateTop, $path);
        $parsed = $this->parseFile($root, $rel);
        if (null === $parsed) {
            throw new \InvalidArgumentException('Markdown document not found or unreadable: '.$rel);
        }
        $sections = array_map(static fn (array $s): array => [
            'slug' => $s['slug'],
            'level' => $s['level'],
            'title' => $s['title'],
            'heading_path' => $s['heading_path'],
            'start_line' => $s['start_line'],
            'end_line' => $s['end_line'],
            'subtree_end_line' => $s['subtree_end_line'],
            'link_count' => count($s['links']),
            'code_spans' => $s['code_spans'],
            'fenced_languages' => $s['fenced_languages'],
        ], $parsed['sections']);

        return [
            'status' => 'completed',
            'summary' => sprintf('%s: %d section(s), %d link(s).', $rel, count($sections), count($parsed['links'])),
            'action' => 'outline',
            'path' => $rel,
            'title' => $parsed['title'],
            'lines' => $parsed['line_count'],
            'sections' => $sections,
            'links' => $parsed['links'],
        ];
    }

    /** @return array<string, mixed> */
    private function readSection(
        string $root,
        string $stateTop,
        string $path,
        string $heading,
        bool $includeSubsections,
    ): array {
        [$path, $heading] = $this->splitPathAnchor($path, $heading);
        $rel = $this->normalizeDocPath($root, $stateTop, $path);
        $parsed = $this->parseFile($root, $rel);
        if (null === $parsed) {
            throw new \InvalidArgumentException('Markdown document not found or unreadable: '.$rel);
        }
        $section = $this->resolveSection($parsed['sections'], $heading);
        if (null === $section) {
            return [
                'status' => 'completed',
                'summary' => sprintf('No section matching %s found in %s.', $heading, $rel),
                'action' => 'section',
                'path' => $rel,
                'query' => $heading,
                'found' => false,
                'section' => null,
                'available_slugs' => array_map(static fn (array $s): string => $s['slug'], $parsed['sections']),
            ];
        }
        $endLine = $includeSubsections ? $section['subtree_end_line'] : $section['end_line'];
        $slice = array_slice($parsed['lines'], $section['start_line'] - 1, $endLine - $section['start_line'] + 1);

        return [
            'status' => 'completed',
            'summary' => sprintf('Read section %s#%s (lines %d-%d).', $rel, $section['slug'], $section['start_line'], $endLine),
            'action' => 'section',
            'path' => $rel,
            'query' => $heading,
            'found' => true,
            'include_subsections' => $includeSubsections,
            'section' => [
                'slug' => $section['slug'],
                'level' => $section['level'],
                'title' => $section['title'],
                'heading_path' => $section['heading_path'],
                'start_line' => $section['start_line'],
                'end_line' => $endLine,
                'links' => $section['links'],
                'code_spans' => $section['code_spans'],
                'content' => implode("\n", $slice),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function search(string $root, string $stateTop, string $query, string $pathFilter, int $limit): array
    {
        $trimmed = trim($query);
        if ('' === $trimmed) {
            throw new \InvalidArgumentException('Docs search requires a non-empty query string.');
        }
        if ($limit < 1 || $limit > 200) {
            throw new \InvalidArgumentException('Docs search limit must be between 1 and 200.');
        }

        $docs = '' !== trim($pathFilter)
            ? [$this->normalizeDocPath($root, $stateTop, $pathFilter)]
            : $this->discoverDocPaths($root, $stateTop);

        $needle = strtolower($trimmed);
        $needleSlug = self::slugify($trimmed);
        $terms = array_values(array_filter(
            explode(' ', strtolower(str_replace(["\t", "\n", "\r"], ' ', $trimmed))),
            static fn (string $t): bool => '' !== $t,
        ));

        $matches = [];
        foreach ($docs as $rel) {
            $parsed = $this->parseFile($root, $rel);
            if (null === $parsed) {
                continue;
            }
            foreach ($parsed['sections'] as $section) {
                $score = 0;
                $matchKind = '';
                $excerpt = '';
                $titleLower = strtolower($section['title']);
                $slugLower = strtolower($section['slug']);

                if ($slugLower === $needle || ('' !== $needleSlug && $slugLower === $needleSlug) || $titleLower === $needle) {
                    $score = 100;
                    $matchKind = 'heading_exact';
                    $excerpt = $section['title'];
                } elseif (str_contains($titleLower, $needle) || str_contains($slugLower, $needle)) {
                    $score = 80;
                    $matchKind = 'heading';
                    $excerpt = $section['title'];
                } else {
                    foreach ($section['code_spans'] as $span) {
                        $spanLower = strtolower($span);
                        if ($spanLower === $needle) {
                            $score = 70;
                            $matchKind = 'code_span_exact';
                            $excerpt = '`'.$span.'`';
                            break;
                        }
                        if ($score < 55 && str_contains($spanLower, $needle)) {
                            $score = 55;
                            $matchKind = 'code_span';
                            $excerpt = '`'.$span.'`';
                        }
                    }
                }

                if ($score < 50) {
                    foreach ($section['links'] as $link) {
                        if (str_contains(strtolower($link['target']), $needle) || str_contains(strtolower($link['label']), $needle)) {
                            $score = 50;
                            $matchKind = 'link';
                            $excerpt = '['.$link['label'].']('.$link['target'].')';
                            break;
                        }
                    }
                }

                if (0 === $score) {
                    $bodyLower = strtolower($section['body']);
                    $phraseMatch = str_contains($bodyLower, $needle);
                    $allTermsMatch = !$phraseMatch && count($terms) > 1 && $this->containsAllTerms($bodyLower, $terms);
                    if ($phraseMatch || $allTermsMatch) {
                        $score = $phraseMatch ? 35 : 25;
                        $matchKind = $phraseMatch ? 'body' : 'body_terms';
                        $excerpt = $this->extractExcerpt($section['body'], $phraseMatch ? $trimmed : $terms[0]);
                    }
                }

                if ($score > 0) {
                    $matches[] = [
                        'path' => $rel,
                        'slug' => $section['slug'],
                        'title' => $section['title'],
                        'heading_path' => $section['heading_path'],
                        'start_line' => $section['start_line'],
                        'end_line' => $section['end_line'],
                        'match_kind' => $matchKind,
                        'score' => $score,
                        'excerpt' => $excerpt,
                    ];
                }
            }
        }

        usort($matches, static fn (array $a, array $b): int => [
            -$a['score'],
            $a['path'],
            $a['start_line'],
        ] <=> [
            -$b['score'],
            $b['path'],
            $b['start_line'],
        ]);

        $total = count($matches);
        $sliced = array_slice($matches, 0, $limit);

        return [
            'status' => 'completed',
            'summary' => sprintf('Found %d Markdown section match(es) for "%s".', $total, $trimmed),
            'action' => 'search',
            'query' => $trimmed,
            'path_filter' => '' !== trim($pathFilter) ? $docs[0] : null,
            'total' => $total,
            'truncated' => $total > count($sliced),
            'matches' => $sliced,
        ];
    }

    /** @return array<string, mixed> */
    private function checkLinks(string $root, string $stateTop, string $pathFilter, bool $brokenOnly): array
    {
        $allDocs = $this->discoverDocPaths($root, $stateTop);
        $parsedCache = [];
        foreach ($allDocs as $rel) {
            $parsed = $this->parseFile($root, $rel);
            if (null !== $parsed) {
                $parsedCache[$rel] = $parsed;
            }
        }

        $targetDocs = '' !== trim($pathFilter)
            ? [$this->normalizeDocPath($root, $stateTop, $pathFilter)]
            : array_keys($parsedCache);

        $results = [];
        $brokenCount = 0;
        foreach ($targetDocs as $rel) {
            $parsed = $parsedCache[$rel] ?? $this->parseFile($root, $rel);
            if (null === $parsed) {
                continue;
            }
            $baseDir = dirname($rel);
            foreach ($parsed['links'] as $link) {
                if ('external' === $link['kind']) {
                    if (!$brokenOnly) {
                        $results[] = $link + ['file' => $rel, 'valid' => true, 'reason' => null];
                    }
                    continue;
                }
                $target = $link['target'];
                $targetFile = $rel;
                $anchor = '';
                $hashPos = strpos($target, '#');
                if (false !== $hashPos) {
                    $filePart = substr($target, 0, $hashPos);
                    $anchor = substr($target, $hashPos + 1);
                } else {
                    $filePart = $target;
                }

                $valid = true;
                $reason = null;
                if ('' !== $filePart) {
                    $resolvedRel = $this->resolveRelativeLink($baseDir, $filePart);
                    if (null === $resolvedRel) {
                        $valid = false;
                        $reason = 'Link escapes project root.';
                    } else {
                        $targetFile = $resolvedRel;
                        $full = $root.'/'.$resolvedRel;
                        if (!file_exists($full)) {
                            $valid = false;
                            $reason = 'Target file does not exist: '.$resolvedRel;
                        }
                    }
                }
                if ($valid && '' !== $anchor && str_ends_with(strtolower($targetFile), '.md')) {
                    $targetDoc = $parsedCache[$targetFile] ?? $this->parseFile($root, $targetFile);
                    $slugs = null !== $targetDoc
                        ? array_map(static fn (array $s): string => $s['slug'], $targetDoc['sections'])
                        : [];
                    if (!in_array(strtolower($anchor), array_map('strtolower', $slugs), true)) {
                        $valid = false;
                        $reason = sprintf('Anchor #%s not found in %s.', $anchor, $targetFile);
                    }
                }
                if (!$valid) {
                    ++$brokenCount;
                }
                if (!$brokenOnly || !$valid) {
                    $results[] = $link + [
                        'file' => $rel,
                        'resolved_target' => $targetFile.('' !== $anchor ? '#'.$anchor : ''),
                        'valid' => $valid,
                        'reason' => $reason,
                    ];
                }
            }
        }

        return [
            'status' => 'completed',
            'summary' => sprintf('Checked links across %d doc(s): %d broken link(s).', count($targetDocs), $brokenCount),
            'action' => 'links',
            'broken_only' => $brokenOnly,
            'broken_count' => $brokenCount,
            'total' => count($results),
            'links' => $results,
        ];
    }

    /** @return array<string, mixed> */
    private function references(string $root, string $stateTop, string $query, int $limit): array
    {
        $trimmed = trim($query);
        if ('' === $trimmed) {
            throw new \InvalidArgumentException('Docs references requires a non-empty semantic node ID or identifier.');
        }
        $hits = $this->referencesForTargets($root, [$trimmed], $limit);

        return [
            'status' => 'completed',
            'summary' => sprintf('Found %d Markdown section(s) referencing "%s".', count($hits), $trimmed),
            'action' => 'references',
            'query' => $trimmed,
            'total' => count($hits),
            'references' => $hits,
        ];
    }

    /** @return array<string, mixed> */
    private function replaceSection(
        string $root,
        string $stateTop,
        string $path,
        string $heading,
        string $body,
        bool $includeSubsections,
    ): array {
        [$path, $heading] = $this->splitPathAnchor($path, $heading);
        $rel = $this->normalizeDocPath($root, $stateTop, $path);
        $parsed = $this->parseFile($root, $rel);
        if (null === $parsed) {
            throw new \InvalidArgumentException('Markdown document not found or unreadable: '.$rel);
        }
        $section = $this->resolveSection($parsed['sections'], $heading, strict: true);
        if (null === $section) {
            throw new \InvalidArgumentException(sprintf('Section "%s" not found in %s.', $heading, $rel));
        }

        $lines = $parsed['lines'];
        $replaceStartIdx = $section['content_start_line'] - 1;
        $endLine = $includeSubsections ? $section['subtree_end_line'] : $section['end_line'];
        $replaceCount = max(0, $endLine - $section['content_start_line'] + 1);

        $normalizedBody = str_replace("\r\n", "\n", trim($body, "\r\n"));
        $replacementLines = '' === $normalizedBody
            ? ['']
            : array_merge([''], explode("\n", $normalizedBody), ['']);

        // Avoid trailing double blank line at EOF.
        if ($endLine >= count($lines) && '' === end($replacementLines)) {
            array_pop($replacementLines);
        }

        array_splice($lines, $replaceStartIdx, $replaceCount, $replacementLines);
        $updated = implode("\n", $lines)."\n";
        $fullPath = $root.'/'.$rel;
        if (false === file_put_contents($fullPath, $updated)) {
            throw new \RuntimeException('Failed to write updated Markdown document: '.$rel);
        }

        return [
            'status' => 'completed',
            'summary' => sprintf('Replaced section %s#%s cleanly.', $rel, $section['slug']),
            'action' => 'replace-section',
            'path' => $rel,
            'slug' => $section['slug'],
            'title' => $section['title'],
            'include_subsections' => $includeSubsections,
            'changes' => [$rel],
        ];
    }

    /** @return array<string, mixed> */
    private function insertSection(
        string $root,
        string $stateTop,
        string $path,
        string $afterHeading,
        string $newHeading,
        string $body,
        ?int $level,
    ): array {
        $rel = $this->normalizeDocPath($root, $stateTop, $path);
        $trimmedHeading = trim($newHeading);
        if ('' === $trimmedHeading) {
            throw new \InvalidArgumentException('insert-section requires a non-empty heading title.');
        }
        $parsed = $this->parseFile($root, $rel);
        if (null === $parsed) {
            throw new \InvalidArgumentException('Markdown document not found or unreadable: '.$rel);
        }
        $lines = $parsed['lines'];
        $insertAtIdx = count($lines);
        $resolvedLevel = $level;

        if ('' !== trim($afterHeading)) {
            $anchor = $this->resolveSection($parsed['sections'], $afterHeading, strict: true);
            if (null === $anchor) {
                throw new \InvalidArgumentException(sprintf('Anchor section "%s" not found in %s.', $afterHeading, $rel));
            }
            $insertAtIdx = $anchor['subtree_end_line'];
            $resolvedLevel ??= $anchor['level'];
        } else {
            $resolvedLevel ??= 2;
        }
        if ($resolvedLevel < 1 || $resolvedLevel > 6) {
            throw new \InvalidArgumentException('Markdown heading level must be between 1 and 6.');
        }

        $headingLine = str_repeat('#', $resolvedLevel).' '.$trimmedHeading;
        $normalizedBody = str_replace("\r\n", "\n", trim($body, "\r\n"));
        $block = [''];
        $block[] = $headingLine;
        if ('' !== $normalizedBody) {
            $block[] = '';
            foreach (explode("\n", $normalizedBody) as $line) {
                $block[] = $line;
            }
        }
        if ($insertAtIdx < count($lines) && '' !== ($lines[$insertAtIdx] ?? '')) {
            $block[] = '';
        }
        $startsWithBlank = '' === ($block[0] ?? null);
        // Avoid double blank line before inserted section.
        if ($insertAtIdx > 0 && '' === trim($lines[$insertAtIdx - 1] ?? '')) {
            array_shift($block);
            $startsWithBlank = false;
        }
        $insertedHeadingLine = $insertAtIdx + ($startsWithBlank ? 2 : 1);

        array_splice($lines, $insertAtIdx, 0, $block);
        $updated = implode("\n", $lines)."\n";
        if (false === file_put_contents($root.'/'.$rel, $updated)) {
            throw new \RuntimeException('Failed to write updated Markdown document: '.$rel);
        }

        $reparsed = $this->parseMarkdown($rel, $updated);
        $assignedSlug = self::slugify($trimmedHeading);
        foreach ($reparsed['sections'] as $sec) {
            if ($sec['start_line'] === $insertedHeadingLine) {
                $assignedSlug = (string) $sec['slug'];
                break;
            }
        }

        return [
            'status' => 'completed',
            'summary' => sprintf('Inserted section "%s" into %s.', $trimmedHeading, $rel),
            'action' => 'insert-section',
            'path' => $rel,
            'slug' => $assignedSlug,
            'heading' => $trimmedHeading,
            'level' => $resolvedLevel,
            'changes' => [$rel],
        ];
    }

    /**
     * Parse a Markdown file into a structured heading/section/link/code-span AST.
     *
     * @return array{
     *     path: string,
     *     title: string,
     *     line_count: int,
     *     lines: list<string>,
     *     sections: list<array<string, mixed>>,
     *     links: list<array<string, mixed>>,
     * }|null
     */
    public function parseFile(string $root, string $rel): ?array
    {
        $full = $root.'/'.$rel;
        if (is_link($full) || !is_file($full) || !is_readable($full)) {
            return null;
        }
        $canonical = realpath($full);
        if (false === $canonical || !str_starts_with($canonical, rtrim($root, '/').'/')) {
            return null;
        }
        $size = filesize($full);
        if (false === $size || $size > self::MAX_FILE_BYTES) {
            return null;
        }
        $raw = file_get_contents($full);
        if (false === $raw) {
            return null;
        }

        return $this->parseMarkdown($rel, $raw);
    }

    /**
     * Pure deterministic CommonMark-style block & inline parser (no regex source scraping).
     *
     * @return array{
     *     path: string,
     *     title: string,
     *     line_count: int,
     *     lines: list<string>,
     *     sections: list<array<string, mixed>>,
     *     links: list<array<string, mixed>>,
     * }
     */
    public function parseMarkdown(string $rel, string $raw): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $raw);
        if (str_ends_with($normalized, "\n")) {
            $normalized = substr($normalized, 0, -1);
        }
        $lines = '' === $normalized ? [] : explode("\n", $normalized);
        $lineCount = count($lines);

        // Pass 1: collect reference-style link definitions outside code fences and frontmatter.
        $refDefs = $this->collectReferenceDefinitions($lines);

        // Pass 2: scan blocks (frontmatter, code fences, ATX/Setext headings).
        $startIdx = 0;
        if ($lineCount >= 2 && '---' === trim($lines[0])) {
            for ($i = 1; $i < $lineCount; ++$i) {
                $t = trim($lines[$i]);
                if ('---' === $t || '...' === $t) {
                    $startIdx = $i + 1;
                    break;
                }
            }
        }

        $headings = [];
        $slugCounts = [];
        $inFence = false;
        $fenceChar = '';
        $fenceLen = 0;
        $inHtmlComment = false;

        for ($i = $startIdx; $i < $lineCount; ++$i) {
            $line = $lines[$i];
            if ($inFence) {
                if ($this->isClosingFence($line, $fenceChar, $fenceLen)) {
                    $inFence = false;
                    $fenceChar = '';
                    $fenceLen = 0;
                }
                continue;
            }
            if (!$inHtmlComment) {
                $fence = $this->detectOpeningFence($line);
                if (null !== $fence) {
                    $inFence = true;
                    $fenceChar = $fence['char'];
                    $fenceLen = $fence['len'];
                    continue;
                }
            }

            $startedInComment = $inHtmlComment;
            $startsWithHtmlComment = !$startedInComment && $this->startsHtmlCommentBlock($line);
            $visibleLine = $this->stripHtmlCommentsFromLine($line, $inHtmlComment);
            if ($startedInComment || $startsWithHtmlComment) {
                continue;
            }

            $atx = $this->parseAtxHeading($visibleLine);
            if (null !== $atx) {
                $slug = $this->uniqueSlug($atx['title'], $slugCounts);
                $headings[] = [
                    'level' => $atx['level'],
                    'title' => $atx['title'],
                    'slug' => $slug,
                    'start_line' => $i + 1,
                    'content_start_line' => $i + 2,
                ];
                continue;
            }

            if (!$inHtmlComment && $i + 1 < $lineCount && '' !== trim($visibleLine)) {
                $setextLevel = $this->parseSetextUnderline($lines[$i + 1]);
                if (null !== $setextLevel && !$this->looksLikeNonSetextParagraph($visibleLine)) {
                    $title = trim($visibleLine);
                    $slug = $this->uniqueSlug($title, $slugCounts);
                    $headings[] = [
                        'level' => $setextLevel,
                        'title' => $title,
                        'slug' => $slug,
                        'start_line' => $i + 1,
                        'content_start_line' => $i + 3,
                    ];
                    ++$i;
                }
            }
        }

        // If a Markdown file has no headings at all, expose a single root document section.
        if ([] === $headings) {
            $headings[] = [
                'level' => 1,
                'title' => basename($rel, '.md'),
                'slug' => self::slugify(basename($rel, '.md')),
                'start_line' => max(1, $startIdx + 1),
                'content_start_line' => max(1, $startIdx + 1),
            ];
        }

        // Compute section spans (own end_line, subtree_end_line) and heading_path hierarchy.
        $sections = [];
        $allLinks = [];
        $stack = [];
        $headingCount = count($headings);

        for ($h = 0; $h < $headingCount; ++$h) {
            $current = $headings[$h];
            while ([] !== $stack && end($stack)['level'] >= $current['level']) {
                array_pop($stack);
            }
            $stack[] = ['level' => $current['level'], 'title' => $current['title']];
            $headingPath = array_map(static fn (array $item): string => $item['title'], $stack);

            $endLine = $h + 1 < $headingCount ? $headings[$h + 1]['start_line'] - 1 : $lineCount;
            $subtreeEndLine = $lineCount;
            for ($n = $h + 1; $n < $headingCount; ++$n) {
                if ($headings[$n]['level'] <= $current['level']) {
                    $subtreeEndLine = $headings[$n]['start_line'] - 1;
                    break;
                }
            }

            $bodyStart = min($lineCount, max(1, $current['content_start_line']));
            $bodyLines = $endLine >= $current['content_start_line']
                ? array_slice($lines, $current['content_start_line'] - 1, $endLine - $current['content_start_line'] + 1)
                : [];

            $inline = $this->extractSectionInline($bodyLines, $current['content_start_line'], $current['slug'], $refDefs);
            foreach ($inline['links'] as $link) {
                $allLinks[] = $link;
            }

            $sections[] = [
                'slug' => $current['slug'],
                'level' => $current['level'],
                'title' => $current['title'],
                'heading_path' => $headingPath,
                'start_line' => $current['start_line'],
                'content_start_line' => $current['content_start_line'],
                'end_line' => max($current['start_line'], $endLine),
                'subtree_end_line' => max($current['start_line'], $subtreeEndLine),
                'body' => implode("\n", $bodyLines),
                'links' => $inline['links'],
                'code_spans' => $inline['code_spans'],
                'fenced_languages' => $inline['fenced_languages'],
            ];
        }

        $title = $sections[0]['title'] ?? basename($rel, '.md');

        return [
            'path' => $rel,
            'title' => $title,
            'line_count' => $lineCount,
            'lines' => $lines,
            'sections' => $sections,
            'links' => $allLinks,
        ];
    }

    /**
     * @param list<string> $lines
     *
     * @return array<string, string>
     */
    private function collectReferenceDefinitions(array $lines): array
    {
        $defs = [];
        $inFence = false;
        $fenceChar = '';
        $fenceLen = 0;
        $inHtmlComment = false;

        foreach ($lines as $line) {
            if ($inFence) {
                if ($this->isClosingFence($line, $fenceChar, $fenceLen)) {
                    $inFence = false;
                }
                continue;
            }
            if (!$inHtmlComment) {
                $fence = $this->detectOpeningFence($line);
                if (null !== $fence) {
                    $inFence = true;
                    $fenceChar = $fence['char'];
                    $fenceLen = $fence['len'];
                    continue;
                }
            }
            $startedInComment = $inHtmlComment;
            $startsWithHtmlComment = !$startedInComment && $this->startsHtmlCommentBlock($line);
            $visibleLine = $this->stripHtmlCommentsFromLine($line, $inHtmlComment);
            if ($startedInComment || $startsWithHtmlComment) {
                continue;
            }
            $trimmed = ltrim($visibleLine);
            if (!str_starts_with($trimmed, '[')) {
                continue;
            }
            $close = strpos($trimmed, ']:');
            if (false === $close || $close <= 1) {
                continue;
            }
            $label = strtolower(trim(substr($trimmed, 1, $close - 1)));
            $rest = trim(substr($trimmed, $close + 2));
            if ('' === $label || '' === $rest) {
                continue;
            }
            $parts = explode(' ', $rest, 2);
            $url = trim($parts[0], '<>');
            if ('' !== $url) {
                $defs[$label] = $url;
            }
        }

        return $defs;
    }

    /**
     * @param list<string>          $bodyLines
     * @param array<string, string> $refDefs
     *
     * @return array{links: list<array<string, mixed>>, code_spans: list<string>, fenced_languages: list<string>}
     */
    private function extractSectionInline(array $bodyLines, int $baseLine, string $sectionSlug, array $refDefs): array
    {
        $links = [];
        $codeSpans = [];
        $fencedLanguages = [];
        $inFence = false;
        $fenceChar = '';
        $fenceLen = 0;
        $inHtmlComment = false;

        foreach ($bodyLines as $offset => $line) {
            $lineNumber = $baseLine + $offset;
            if ($inFence) {
                if ($this->isClosingFence($line, $fenceChar, $fenceLen)) {
                    $inFence = false;
                    $fenceChar = '';
                    $fenceLen = 0;
                }
                continue;
            }
            if (!$inHtmlComment) {
                $fence = $this->detectOpeningFence($line);
                if (null !== $fence) {
                    $inFence = true;
                    $fenceChar = $fence['char'];
                    $fenceLen = $fence['len'];
                    if ('' !== $fence['lang']) {
                        $fencedLanguages[$fence['lang']] = true;
                    }
                    continue;
                }
            }

            $line = $this->stripHtmlCommentsFromLine($line, $inHtmlComment);
            if ('' === $line) {
                continue;
            }

            // Scan inline code spans and Markdown links in a single character walk.
            $len = strlen($line);
            $i = 0;
            while ($i < $len) {
                $ch = $line[$i];
                if ('`' === $ch) {
                    $ticks = 1;
                    while ($i + $ticks < $len && '`' === $line[$i + $ticks]) {
                        ++$ticks;
                    }
                    $delim = str_repeat('`', $ticks);
                    $end = strpos($line, $delim, $i + $ticks);
                    if (false !== $end) {
                        $span = trim(substr($line, $i + $ticks, $end - $i - $ticks));
                        if ('' !== $span) {
                            $codeSpans[$span] = true;
                        }
                        $i = $end + $ticks;
                        continue;
                    }
                    $i += $ticks;
                    continue;
                }

                // Skip image syntax ![alt](url) for doc links? Keep checking relative paths only for non-images.
                if ('[' === $ch && (0 === $i || '!' !== $line[$i - 1])) {
                    $closeBracket = $this->findClosingBracket($line, $i + 1);
                    if (null !== $closeBracket && $closeBracket + 1 < $len) {
                        $label = substr($line, $i + 1, $closeBracket - $i - 1);
                        $next = $line[$closeBracket + 1];
                        if ('(' === $next) {
                            $closeParen = $this->findClosingParen($line, $closeBracket + 2);
                            if (null !== $closeParen) {
                                $rawTarget = trim(substr($line, $closeBracket + 2, $closeParen - $closeBracket - 2));
                                $target = $this->stripLinkTitle($rawTarget);
                                if ('' !== $target) {
                                    $links[] = [
                                        'label' => $label,
                                        'target' => $target,
                                        'kind' => $this->classifyLinkTarget($target),
                                        'line' => $lineNumber,
                                        'section_slug' => $sectionSlug,
                                    ];
                                }
                                $i = $closeParen + 1;
                                continue;
                            }
                        } elseif ('[' === $next) {
                            $closeRef = strpos($line, ']', $closeBracket + 2);
                            if (false !== $closeRef) {
                                $refKey = strtolower(trim(substr($line, $closeBracket + 2, $closeRef - $closeBracket - 2)));
                                if ('' === $refKey) {
                                    $refKey = strtolower(trim($label));
                                }
                                if (isset($refDefs[$refKey])) {
                                    $target = $refDefs[$refKey];
                                    $links[] = [
                                        'label' => $label,
                                        'target' => $target,
                                        'kind' => $this->classifyLinkTarget($target),
                                        'line' => $lineNumber,
                                        'section_slug' => $sectionSlug,
                                    ];
                                }
                                $i = $closeRef + 1;
                                continue;
                            }
                        }
                    }
                }
                ++$i;
            }
        }

        $spanList = array_keys($codeSpans);
        sort($spanList, SORT_STRING);
        $langList = array_keys($fencedLanguages);
        sort($langList, SORT_STRING);

        return [
            'links' => $links,
            'code_spans' => $spanList,
            'fenced_languages' => $langList,
        ];
    }

    private function startsHtmlCommentBlock(string $line): bool
    {
        $trimmed = ltrim($line, ' ');

        return (strlen($line) - strlen($trimmed)) <= 3 && str_starts_with($trimmed, '<!--');
    }

    /**
     * Strip HTML comments (`<!-- ... -->`) from a Markdown line while preserving inline code spans
     * and carrying multiline comment state into subsequent lines.
     */
    private function stripHtmlCommentsFromLine(string $line, bool &$inHtmlComment): string
    {
        $len = strlen($line);
        $pos = 0;
        $out = '';

        while ($pos < $len) {
            if ($inHtmlComment) {
                $end = strpos($line, '-->', $pos);
                if (false === $end) {
                    return $out;
                }
                $inHtmlComment = false;
                $pos = $end + 3;
                continue;
            }

            if ('`' === $line[$pos]) {
                $ticks = 1;
                while ($pos + $ticks < $len && '`' === $line[$pos + $ticks]) {
                    ++$ticks;
                }
                $delim = str_repeat('`', $ticks);
                $end = strpos($line, $delim, $pos + $ticks);
                if (false !== $end) {
                    $out .= substr($line, $pos, ($end + $ticks) - $pos);
                    $pos = $end + $ticks;
                    continue;
                }
                $out .= substr($line, $pos, $ticks);
                $pos += $ticks;
                continue;
            }

            if (substr_compare($line, '<!--', $pos, 4) === 0) {
                $inHtmlComment = true;
                $pos += 4;
                continue;
            }

            $out .= $line[$pos];
            ++$pos;
        }

        return $out;
    }

    /** @return array{char: string, len: int, lang: string}|null */
    private function detectOpeningFence(string $line): ?array
    {
        $trimmed = ltrim($line, ' ');
        $indent = strlen($line) - strlen($trimmed);
        if ($indent > 3 || '' === $trimmed) {
            return null;
        }
        $ch = $trimmed[0];
        if ('`' !== $ch && '~' !== $ch) {
            return null;
        }
        $len = 0;
        while ($len < strlen($trimmed) && $trimmed[$len] === $ch) {
            ++$len;
        }
        if ($len < 3) {
            return null;
        }
        $info = trim(substr($trimmed, $len));
        if ('`' === $ch && str_contains($info, '`')) {
            return null;
        }
        $lang = '' === $info ? '' : strtolower(explode(' ', $info, 2)[0]);

        return ['char' => $ch, 'len' => $len, 'lang' => $lang];
    }

    private function isClosingFence(string $line, string $char, int $minLen): bool
    {
        $trimmed = ltrim($line, ' ');
        $indent = strlen($line) - strlen($trimmed);
        if ($indent > 3 || '' === $trimmed || $trimmed[0] !== $char) {
            return false;
        }
        $len = 0;
        while ($len < strlen($trimmed) && $trimmed[$len] === $char) {
            ++$len;
        }

        return $len >= $minLen && '' === trim(substr($trimmed, $len));
    }

    /** @return array{level: int, title: string}|null */
    private function parseAtxHeading(string $line): ?array
    {
        $trimmed = ltrim($line, ' ');
        $indent = strlen($line) - strlen($trimmed);
        if ($indent > 3 || '' === $trimmed || '#' !== $trimmed[0]) {
            return null;
        }
        $level = 0;
        while ($level < strlen($trimmed) && '#' === $trimmed[$level] && $level <= 6) {
            ++$level;
        }
        if ($level < 1 || $level > 6) {
            return null;
        }
        $rest = substr($trimmed, $level);
        if ('' !== $rest && ' ' !== $rest[0] && "\t" !== $rest[0]) {
            return null;
        }
        $title = trim($rest);
        // Strip optional closing ATX hashes preceded by whitespace.
        $rtrimmed = rtrim($title, '#');
        if ($rtrimmed !== $title && ('' === $rtrimmed || ' ' === substr($rtrimmed, -1) || "\t" === substr($rtrimmed, -1))) {
            $title = trim($rtrimmed);
        }
        if ('' === $title) {
            return null;
        }

        return ['level' => $level, 'title' => $title];
    }

    private function parseSetextUnderline(string $line): ?int
    {
        $trimmed = ltrim($line, ' ');
        if (strlen($line) - strlen($trimmed) > 3) {
            return null;
        }
        $trimmed = rtrim($trimmed);
        if (strlen($trimmed) < 2) {
            return null;
        }
        $ch = $trimmed[0];
        if ('=' !== $ch && '-' !== $ch) {
            return null;
        }
        if (strspn($trimmed, $ch) !== strlen($trimmed)) {
            return null;
        }

        return '=' === $ch ? 1 : 2;
    }

    private function looksLikeNonSetextParagraph(string $line): bool
    {
        $trimmed = ltrim($line);

        return '' === $trimmed
            || str_starts_with($trimmed, '- ')
            || str_starts_with($trimmed, '* ')
            || str_starts_with($trimmed, '+ ')
            || str_starts_with($trimmed, '> ')
            || str_starts_with($trimmed, '|');
    }

    /** @param array<string, bool|int> $usedSlugs */
    private function uniqueSlug(string $title, array &$usedSlugs): string
    {
        $base = self::slugify($title);
        if ('' === $base) {
            $base = 'section';
        }
        if (!isset($usedSlugs[$base])) {
            $usedSlugs[$base] = true;

            return $base;
        }
        $suffix = 1;
        while (isset($usedSlugs[$base.'-'.$suffix])) {
            ++$suffix;
        }
        $slug = $base.'-'.$suffix;
        $usedSlugs[$slug] = true;

        return $slug;
    }

    public static function slugify(string $text): string
    {
        // Strip inline backticks and common emphasis markers before slugifying.
        $clean = str_replace(['`', '*', '_'], '', strtolower(trim($text)));
        $out = '';
        $prevDash = false;
        $len = strlen($clean);
        for ($i = 0; $i < $len; ++$i) {
            $c = $clean[$i];
            if (($c >= 'a' && $c <= 'z') || ($c >= '0' && $c <= '9')) {
                $out .= $c;
                $prevDash = false;
            } elseif (' ' === $c || '-' === $c || '/' === $c || '.' === $c) {
                if ('' !== $out && !$prevDash) {
                    $out .= '-';
                    $prevDash = true;
                }
            }
        }

        return rtrim($out, '-');
    }

    private function findClosingBracket(string $line, int $start): ?int
    {
        $depth = 1;
        $len = strlen($line);
        for ($i = $start; $i < $len; ++$i) {
            $c = $line[$i];
            if ('\\' === $c && $i + 1 < $len) {
                ++$i;
                continue;
            }
            if ('[' === $c) {
                ++$depth;
            } elseif (']' === $c) {
                --$depth;
                if (0 === $depth) {
                    return $i;
                }
            }
        }

        return null;
    }

    private function findClosingParen(string $line, int $start): ?int
    {
        $depth = 1;
        $len = strlen($line);
        for ($i = $start; $i < $len; ++$i) {
            $c = $line[$i];
            if ('\\' === $c && $i + 1 < $len) {
                ++$i;
                continue;
            }
            if ('(' === $c) {
                ++$depth;
            } elseif (')' === $c) {
                --$depth;
                if (0 === $depth) {
                    return $i;
                }
            }
        }

        return null;
    }

    private function stripLinkTitle(string $raw): string
    {
        $raw = trim($raw);
        if ('' === $raw) {
            return '';
        }
        if ('<' === $raw[0]) {
            $end = strpos($raw, '>');
            if (false !== $end) {
                return substr($raw, 1, $end - 1);
            }
        }
        $space = strpbrk($raw, " \t");

        return false === $space ? $raw : substr($raw, 0, strlen($raw) - strlen($space));
    }

    private function classifyLinkTarget(string $target): string
    {
        $lower = strtolower($target);
        if (str_starts_with($lower, 'http://') || str_starts_with($lower, 'https://') || str_starts_with($lower, 'mailto:')) {
            return 'external';
        }
        if (str_starts_with($target, '#')) {
            return 'anchor';
        }

        return 'relative';
    }

    private function resolveRelativeLink(string $baseDir, string $filePart): ?string
    {
        if (str_starts_with($filePart, '/') || str_contains($filePart, '\\')) {
            return null;
        }
        $parts = '.' === $baseDir || '' === $baseDir ? [] : explode('/', $baseDir);
        foreach (explode('/', $filePart) as $segment) {
            if ('' === $segment || '.' === $segment) {
                continue;
            }
            if ('..' === $segment) {
                if ([] === $parts) {
                    return null;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }

        return implode('/', $parts);
    }

    /**
     * @param list<array<string, mixed>> $sections
     *
     * @return array<string, mixed>|null
     */
    private function resolveSection(array $sections, string $query, bool $strict = false): ?array
    {
        $trimmed = ltrim(trim($query), '#');
        if ('' === $trimmed) {
            throw new \InvalidArgumentException('Section query must be a non-empty heading title or slug.');
        }
        $lower = strtolower($trimmed);
        $slugQuery = self::slugify($trimmed);

        // Pass 1: exact case-sensitive slug match (always uniquely identifies one section).
        foreach ($sections as $section) {
            if ($section['slug'] === $trimmed) {
                return $section;
            }
        }
        // Pass 2: exact title match; fail closed under strict mode when duplicate titles exist.
        $exactTitleMatches = [];
        foreach ($sections as $section) {
            if (strtolower($section['title']) === $lower) {
                $exactTitleMatches[] = $section;
            }
        }
        if (1 === count($exactTitleMatches)) {
            return $exactTitleMatches[0];
        }
        if ($strict && count($exactTitleMatches) > 1) {
            throw new \InvalidArgumentException(sprintf(
                'Ambiguous section "%s" matched %d headings (%s). Pass an exact slug.',
                $query,
                count($exactTitleMatches),
                implode(', ', array_map(static fn (array $s): string => $s['slug'], $exactTitleMatches)),
            ));
        }
        if ([] !== $exactTitleMatches) {
            return $exactTitleMatches[0];
        }
        // Pass 3: case-insensitive / slugified exact slug match.
        foreach ($sections as $section) {
            if (strtolower($section['slug']) === $lower || ('' !== $slugQuery && strtolower($section['slug']) === $slugQuery)) {
                return $section;
            }
        }
        $partials = [];
        foreach ($sections as $section) {
            if (str_contains(strtolower($section['title']), $lower) || str_contains(strtolower($section['slug']), $lower)) {
                $partials[] = $section;
            }
        }
        if (1 === count($partials)) {
            return $partials[0];
        }
        if ($strict && count($partials) > 1) {
            throw new \InvalidArgumentException(sprintf(
                'Ambiguous section "%s" matched %d headings (%s). Pass an exact slug.',
                $query,
                count($partials),
                implode(', ', array_map(static fn (array $s): string => $s['slug'], $partials)),
            ));
        }

        return $partials[0] ?? null;
    }

    /** @return array{0: string, 1: string} */
    private function splitPathAnchor(string $path, string $heading): array
    {
        if ('' === trim($heading) && str_contains($path, '#')) {
            [$p, $h] = explode('#', $path, 2);

            return [$p, $h];
        }

        return [$path, $heading];
    }

    /** @return list<string> */
    private function semanticTokens(string $target): array
    {
        $trimmed = trim($target);
        if ('' === $trimmed) {
            return [];
        }
        $tokens = [$trimmed];
        $colon = strpos($trimmed, ':');
        if (false !== $colon) {
            $kind = substr($trimmed, 0, $colon);
            $name = substr($trimmed, $colon + 1);
            if (in_array($kind, SymfonyGraph::VALID_KINDS, true)) {
                $tokens[] = $name;
                if ('config' === $kind && str_contains($name, '#')) {
                    [$cfgFile, $cfgKey] = explode('#', $name, 2);
                    $tokens[] = $cfgFile;
                    if ('' !== $cfgKey) {
                        $tokens[] = $cfgKey;
                    }
                }
                if ('translation' === $kind && str_contains($name, ':')) {
                    [, $trKey] = explode(':', $name, 2);
                    if ('' !== $trKey) {
                        $tokens[] = $trKey;
                    }
                }
                if (str_contains($name, '::')) {
                    [$cls] = explode('::', $name, 2);
                    $tokens[] = $cls;
                    $short = $this->shortClassName($cls);
                    if (null !== $short) {
                        $tokens[] = $short.'::'.substr($name, strlen($cls) + 2);
                    }
                } elseif (str_contains($name, '\\')) {
                    $short = $this->shortClassName($name);
                    if (null !== $short && strlen($short) >= 4) {
                        $tokens[] = $short;
                    }
                }
            }
        }
        $out = [];
        foreach ($tokens as $tok) {
            $t = ltrim(trim($tok), '\\');
            if (strlen($t) >= 3) {
                $out[strtolower($t)] = $t;
            }
        }

        return array_values($out);
    }

    private function shortClassName(string $fqcn): ?string
    {
        $pos = strrpos($fqcn, '\\');

        return false === $pos ? null : substr($fqcn, $pos + 1);
    }

    /**
     * @param array<string, mixed> $section
     * @param list<string>         $tokens
     */
    private function sectionMatchesTokens(array $section, array $tokens): ?string
    {
        $titleLower = strtolower($section['title']);
        foreach ($tokens as $token) {
            $needle = strtolower($token);
            if (str_contains($titleLower, $needle)) {
                return 'heading';
            }
            foreach ($section['code_spans'] as $span) {
                $spanLower = strtolower($span);
                if ($spanLower === $needle || str_contains($spanLower, $needle)) {
                    return 'code_span';
                }
            }
            foreach ($section['links'] as $link) {
                if (str_contains(strtolower($link['target']), $needle)) {
                    return 'link';
                }
            }
        }
        $bodyLower = strtolower($section['body']);
        foreach ($tokens as $token) {
            if (strlen($token) >= 5 && str_contains($bodyLower, strtolower($token))) {
                return 'body';
            }
        }

        return null;
    }

    /** @param list<string> $terms */
    private function containsAllTerms(string $haystack, array $terms): bool
    {
        foreach ($terms as $term) {
            if (!str_contains($haystack, $term)) {
                return false;
            }
        }

        return true;
    }

    private function extractExcerpt(string $body, string $needle): string
    {
        foreach (explode("\n", $body) as $line) {
            $trimmed = trim($line);
            if ('' !== $trimmed && str_contains(strtolower($trimmed), strtolower($needle))) {
                return strlen($trimmed) > 180 ? substr($trimmed, 0, 177).'...' : $trimmed;
            }
        }

        return '';
    }

    private function stateTopDirectory(string $root): string
    {
        $composerPath = $root.'/composer.json';
        if (is_file($composerPath) && is_readable($composerPath)) {
            try {
                $decoded = json_decode((string) file_get_contents($composerPath), true, 64, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $config = Config::fromComposer($decoded);

                    return explode('/', $config->stateDir)[0];
                }
            } catch (\Throwable) {
                // Fall back to default state directory name.
            }
        }

        return Config::DEFAULT_STATE_DIR;
    }

    private function normalizeDocPath(string $root, string $stateTop, string $path): string
    {
        $trimmed = trim($path);
        if ('' === $trimmed) {
            throw new \InvalidArgumentException('Specify a project-relative Markdown file path (e.g. README.md or docs/CONFIGURATION.md).');
        }
        while (str_starts_with($trimmed, './')) {
            $trimmed = substr($trimmed, 2);
        }
        $rel = ProjectPath::relative($trimmed);
        if (!str_ends_with(strtolower($rel), '.md')) {
            throw new \InvalidArgumentException('Only Markdown (.md) project files are supported by symple docs.');
        }
        $first = explode('/', $rel)[0];
        if ($first === $stateTop || in_array($first, self::EXCLUDED_DIRS, true)) {
            throw new \InvalidArgumentException('Excluded path cannot be accessed via symple docs: '.$rel);
        }

        return $rel;
    }

    /** @return list<string> */
    private function discoverDocPaths(string $root, string $stateTop): array
    {
        $excluded = array_fill_keys(array_merge(self::EXCLUDED_DIRS, [$stateTop]), true);
        $docs = [];
        $queue = [''];
        while ([] !== $queue && count($docs) < self::MAX_DOCS) {
            $relDir = array_shift($queue);
            $fullDir = '' === $relDir ? $root : $root.'/'.$relDir;
            $entries = @scandir($fullDir);
            if (false === $entries) {
                continue;
            }
            sort($entries, SORT_STRING);
            foreach ($entries as $entry) {
                if ('.' === $entry || '..' === $entry) {
                    continue;
                }
                if ('' === $relDir && isset($excluded[$entry])) {
                    continue;
                }
                $rel = '' === $relDir ? $entry : $relDir.'/'.$entry;
                $full = $root.'/'.$rel;
                if (is_link($full)) {
                    continue;
                }
                if (is_dir($full)) {
                    if (isset($excluded[$entry])) {
                        continue;
                    }
                    $queue[] = $rel;
                    continue;
                }
                if (is_file($full) && str_ends_with(strtolower($entry), '.md')) {
                    $docs[] = $rel;
                    if (count($docs) >= self::MAX_DOCS) {
                        break;
                    }
                }
            }
        }
        sort($docs, SORT_STRING);

        return $docs;
    }
}
