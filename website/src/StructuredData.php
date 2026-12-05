<?php

declare(strict_types=1);

namespace Xormania\Website;

/**
 * Generates Schema.org JSON-LD graphs for SEO and Answer Engine Optimization (AEO).
 */
final class StructuredData
{
    private const MIT_LICENSE = 'https://opensource.org/licenses/MIT';

    /**
     * @param array<string, mixed>                                                                $site
     * @param array<string, array{section: string, file: string, title: string, description: string}> $guides
     */
    public static function home(
        array $site,
        string $siteUrl,
        string $ogImage,
        ?string $version,
        ?string $lastmod,
        array $guides,
    ): string {
        $base = rtrim($siteUrl, '/');
        $siteId = $base.'/#website';
        $softwareId = $base.'/#software';

        $guideItems = [];
        $position = 1;
        foreach ($guides as $slug => $guide) {
            $guideItems[] = [
                '@type' => 'ListItem',
                'position' => $position++,
                'name' => $guide['title'],
                'description' => $guide['description'],
                'url' => $base.'/'.$slug.'/',
            ];
        }

        $software = array_filter([
            '@type' => 'SoftwareSourceCode',
            '@id' => $softwareId,
            'name' => $site['name'],
            'alternateName' => $site['package'] ?? null,
            'description' => $site['description'],
            'url' => $base.'/',
            'codeRepository' => $site['repository'],
            'downloadUrl' => $site['packagist'] ?? null,
            'license' => $site['license_url'] ?? self::MIT_LICENSE,
            'programmingLanguage' => $site['programming_languages'] ?? ['PHP'],
            'runtimePlatform' => $site['runtime_platform'] ?? 'Symfony',
            'softwareVersion' => $version,
            'dateModified' => $lastmod,
            'image' => $ogImage,
            'keywords' => $site['keywords'] ?? null,
        ], static fn (mixed $v): bool => null !== $v && '' !== $v);

        return self::encode([
            '@context' => 'https://schema.org',
            '@graph' => [
                [
                    '@type' => 'WebSite',
                    '@id' => $siteId,
                    'name' => $site['name'],
                    'url' => $base.'/',
                    'description' => $site['description'],
                    'inLanguage' => 'en',
                    'about' => ['@id' => $softwareId],
                ],
                $software,
                [
                    '@type' => 'ItemList',
                    'name' => $site['name'].' documentation guides',
                    'itemListElement' => $guideItems,
                ],
            ],
        ]);
    }

    public static function guide(
        string $siteName,
        string $title,
        string $description,
        string $canonical,
        string $markdownUrl,
        string $siteUrl,
        string $ogImage,
        ?string $lastmod,
    ): string {
        $base = rtrim($siteUrl, '/');
        $article = array_filter([
            '@type' => 'TechArticle',
            'headline' => $title,
            'description' => $description,
            'url' => $canonical,
            'inLanguage' => 'en',
            'image' => $ogImage,
            'dateModified' => $lastmod,
            'about' => ['@id' => $base.'/#software'],
            'isPartOf' => ['@id' => $base.'/#website'],
            'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $canonical],
            'encoding' => [
                '@type' => 'MediaObject',
                'encodingFormat' => 'text/markdown',
                'contentUrl' => $markdownUrl,
            ],
        ], static fn (mixed $v): bool => null !== $v);

        return self::encode([
            '@context' => 'https://schema.org',
            '@graph' => [
                $article,
                self::breadcrumbs([
                    [$siteName, $base.'/'],
                    ['Guides', $base.'/#guides'],
                    [$title, $canonical],
                ]),
            ],
        ]);
    }

    /** @param list<array{0: string, 1: string}> $items */
    private static function breadcrumbs(array $items): array
    {
        $elements = [];
        foreach ($items as $index => [$name, $url]) {
            $elements[] = [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $name,
                'item' => $url,
            ];
        }

        return [
            '@type' => 'BreadcrumbList',
            'itemListElement' => $elements,
        ];
    }

    /** @param array<string, mixed> $graph */
    private static function encode(array $graph): string
    {
        return json_encode(
            $graph,
            \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_THROW_ON_ERROR,
        );
    }
}
