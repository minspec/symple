<?php

declare(strict_types=1);

namespace Xormania\Website;

use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * Builds the static documentation website with full SEO and AEO exports from website/site.json.
 */
final class Website
{
    /** @var array<string, mixed> */
    private readonly array $config;
    private readonly GuideDocs $guides;
    private readonly Environment $twig;
    private readonly string $ref;
    private readonly string $basePath;
    private readonly ?string $lastmod;

    /** @var array<string, string> */
    private array $assetMap = [];

    public function __construct(
        private readonly string $sourceRoot,
        string $basePath,
        private readonly string $siteUrl,
        private readonly ?string $release = null,
        private readonly string $branch = 'main',
        private readonly ?string $commit = null,
        ?string $lastmod = null,
    ) {
        if ('' !== $basePath && !preg_match('#^(?:/[a-zA-Z0-9_-][a-zA-Z0-9._-]*)+$#D', $basePath)) {
            throw new \InvalidArgumentException('Use a base path such as /uxor-companion, or omit it for the root.');
        }
        if (!filter_var($siteUrl, \FILTER_VALIDATE_URL)
            || !in_array(parse_url($siteUrl, \PHP_URL_SCHEME), ['http', 'https'], true)
            || null !== parse_url($siteUrl, \PHP_URL_QUERY)
            || null !== parse_url($siteUrl, \PHP_URL_FRAGMENT)) {
            throw new \InvalidArgumentException('The public site URL must be an absolute HTTP(S) URL without a query or fragment.');
        }
        if (null !== $lastmod && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $lastmod)) {
            throw new \InvalidArgumentException('The lastmod date must use YYYY-MM-DD format.');
        }

        $configFile = $sourceRoot.'/website/site.json';
        if (!is_file($configFile)) {
            throw new \RuntimeException('Missing website configuration: '.$configFile);
        }

        /** @var array<string, mixed> $config */
        $config = json_decode((new Filesystem())->readFile($configFile), true, flags: \JSON_THROW_ON_ERROR);
        foreach (['name', 'title', 'description', 'hero_lead', 'repository', 'guides'] as $required) {
            if (!isset($config[$required])) {
                throw new \InvalidArgumentException('website/site.json is missing required key: '.$required);
            }
        }

        $this->config = $config;
        $this->basePath = $basePath;
        $this->lastmod = $lastmod;
        $this->ref = $release ?? $branch;
        $this->guides = new GuideDocs($sourceRoot, (string) $config['repository'], $basePath, $config['guides']);

        $loader = new FilesystemLoader(__DIR__.'/../templates');
        $this->twig = new Environment($loader, ['strict_variables' => true, 'autoescape' => 'name']);
        $this->twig->addExtension(new InlineMarkdownExtension());
        $this->twig->addFunction(new TwigFunction('asset', $this->assetPath(...)));
        $this->twig->addFunction(new TwigFunction('page_url', $this->pageUrl(...)));

        $this->twig->addGlobal('site', $config);
        $this->twig->addGlobal('repository', (string) $config['repository']);
        $this->twig->addGlobal('guides', $this->guides->all());
        $this->twig->addGlobal('guide_sections', $this->guides->sections());
        $this->twig->addGlobal('ref', $this->ref);
        $this->twig->addGlobal('release', $release);
        $this->twig->addGlobal('branch', $branch);
        $this->twig->addGlobal('commit', $commit);
        $this->twig->addGlobal('base_path', $basePath);
        $this->twig->addGlobal('site_url', rtrim($siteUrl, '/'));
    }

    public static function pagesUrl(string $repository, string $basePath): string
    {
        if (!preg_match('#^https://github\.com/([a-zA-Z0-9-]+)/#', $repository, $owner)) {
            throw new \InvalidArgumentException('Pass --site-url for a repository hosted outside GitHub.');
        }

        return 'https://'.strtolower($owner[1]).'.github.io'.$basePath;
    }

    public function build(string $output, bool $checkLinks = false): void
    {
        $files = new Filesystem();
        $site = rtrim($this->siteUrl, '/');
        $siteName = (string) $this->config['name'];

        $assetsDir = __DIR__.'/../assets';
        $this->assetMap = WebsiteAssets::publish($assetsDir, $output.'/website-assets', ['site.css', 'site.js']);
        $assetPrefix = $this->basePath.'/website-assets/';
        $ogImage = $site.'/website-assets/'.($this->assetMap['og-image.jpg'] ?? 'og-image.jpg');
        $this->twig->addGlobal('og_image', $ogImage);
        $this->twig->addGlobal('inline_css', WebsiteAssets::inlineCss($assetsDir.'/site.css', $this->assetMap, $assetPrefix));
        $this->twig->addGlobal('inline_js', WebsiteAssets::inlineJs($assetsDir.'/site.js'));

        $pages = [];
        $savePage = function (string $path, string $template, array $data) use ($output, $files, &$pages, $site): void {
            $canonical = $site.$path;
            $files->dumpFile($output.$path.'index.html', $this->twig->render($template, $data + ['canonical' => $canonical]));
            $pages[] = $canonical;
        };

        $savePage('/', 'index.html.twig', [
            'json_ld' => StructuredData::home(
                $this->config,
                $site,
                $ogImage,
                $this->release,
                $this->lastmod,
                $this->guides->all(),
            ),
        ]);

        $guideMarkdown = [];
        foreach ($this->guides->all() as $slug => $guide) {
            $canonical = $site.'/'.$slug.'/';
            $markdownUrl = $site.'/'.$slug.'.md';
            $savePage('/'.$slug.'/', 'guide.html.twig', [
                'name' => $slug,
                'json_ld' => StructuredData::guide(
                    $siteName,
                    $guide['title'],
                    $guide['description'],
                    $canonical,
                    $markdownUrl,
                    $site,
                    $ogImage,
                    $this->lastmod,
                ),
            ] + $this->guides->render($slug, $this->ref) + $guide);

            $markdown = $this->guides->markdown($slug, $this->ref);
            $guideMarkdown[$slug] = $markdown;
            $files->dumpFile($output.'/'.$slug.'.md', $markdown);
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        $lastmodTag = null !== $this->lastmod ? '<lastmod>'.$this->lastmod.'</lastmod>' : '';
        foreach ($pages as $canonical) {
            $xml .= '  <url><loc>'.htmlspecialchars($canonical, \ENT_XML1).'</loc>'.$lastmodTag.'</url>'."\n";
        }
        $files->dumpFile($output.'/sitemap.xml', $xml."</urlset>\n");
        $files->dumpFile($output.'/robots.txt', "User-agent: *\nAllow: /\n\nSitemap: {$site}/sitemap.xml\n");
        $files->dumpFile($output.'/llms.txt', $this->llms($site));
        $files->dumpFile($output.'/llms-full.txt', $this->llmsFull($site, $guideMarkdown));
        $files->dumpFile($output.'/catalog.json', $this->catalogJson($site));
        $files->dumpFile($output.'/404.html', $this->twig->render('404.html.twig', ['canonical' => null, 'json_ld' => null]));

        if (null !== $this->commit) {
            $files->dumpFile($output.'/release.json', json_encode(array_filter([
                'version' => $this->release,
                'ref' => $this->ref,
                'commit' => $this->commit,
                'repository' => (string) $this->config['repository'],
            ], static fn (mixed $v): bool => null !== $v), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n");
        }

        if ($checkLinks) {
            $this->verifyInternalLinks($output);
        }
    }

    private function assetPath(string $logicalName): string
    {
        $emitted = $this->assetMap[$logicalName] ?? $logicalName;

        return $this->basePath.'/website-assets/'.$emitted;
    }

    private function pageUrl(string $path = '/'): string
    {
        $normalized = '/'.ltrim($path, '/');

        return $this->basePath.$normalized;
    }

    private function llms(string $site): string
    {
        $lines = [
            '# '.(string) $this->config['name'],
            '',
            '> '.(string) $this->config['description'],
            '',
        ];

        if (isset($this->config['install']['command']) && is_string($this->config['install']['command'])) {
            $lines[] = 'Install: `'.$this->config['install']['command'].'`';
            $lines[] = '';
        }

        $allGuides = $this->guides->all();
        $lines[] = '## Stable entry points';
        $lines[] = '';
        $lines[] = "- [Home]({$site}/): Overview, install command, capabilities, and guide directory.";
        if (isset($allGuides['install'])) {
            $lines[] = "- [Install]({$site}/install/): Installation and quickstart guide ([Markdown]({$site}/install.md)).";
        }
        if (isset($allGuides['docs'])) {
            $lines[] = "- [Docs]({$site}/docs/): Primary CLI and operations reference ([Markdown]({$site}/docs.md)).";
        }
        if (isset($allGuides['changelog'])) {
            $lines[] = "- [Changelog]({$site}/changelog/): Release history and notable changes ([Markdown]({$site}/changelog.md)).";
        }
        $lines[] = "- [LLMs index]({$site}/llms.txt): Machine-readable index for coding agents and crawlers.";
        $lines[] = '';

        foreach ($this->guides->sections() as $section) {
            $lines[] = '## '.$section['title'];
            $lines[] = '';
            foreach ($section['guides'] as $slug => $guide) {
                $lines[] = \sprintf('- [%s](%s/%s.md): %s', $guide['title'], $site, $slug, $guide['description']);
            }
            $lines[] = '';
        }

        $lines[] = '## Machine-readable exports';
        $lines[] = '';
        $lines[] = "- [Full documentation corpus]({$site}/llms-full.txt): All published guides concatenated into one Markdown file.";
        $lines[] = "- [Documentation catalog JSON]({$site}/catalog.json): Structured package metadata, install command, capabilities, and guide URLs.";
        $lines[] = "- [Sitemap]({$site}/sitemap.xml): Canonical HTML URLs of the site.";
        $lines[] = '';

        if (!empty($this->config['ecosystem']) && is_array($this->config['ecosystem'])) {
            $lines[] = '## Ecosystem';
            $lines[] = '';
            foreach ($this->config['ecosystem'] as $item) {
                $lines[] = \sprintf('- [%s](%s): %s', $item['title'], $item['url'], $item['description'] ?? '');
            }
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /** @param array<string, string> $guideMarkdown */
    private function llmsFull(string $site, array $guideMarkdown): string
    {
        $header = [
            '# '.(string) $this->config['name'].' — Full Documentation',
            '',
            '> '.(string) $this->config['description'],
            '',
            "- Website: {$site}/",
            "- Index: {$site}/llms.txt",
            "- Catalog JSON: {$site}/catalog.json",
            '- Repository: '.(string) $this->config['repository'],
        ];
        if (!empty($this->config['packagist'])) {
            $header[] = '- Packagist: '.(string) $this->config['packagist'];
        }
        if (!empty($this->config['package'])) {
            $header[] = '- Package: `'.(string) $this->config['package'].'`';
        }
        $header[] = "- Ref: {$this->ref}";

        $parts = [implode("\n", $header)."\n"];

        $rebase = static fn (string $markdown): string => DocMarkup::resolveMarkdownLinks(
            $markdown,
            '',
            static fn (string $path): string => $site.'/'.$path,
        );

        foreach ($this->guides->all() as $slug => $guide) {
            $parts[] = "<!-- Guide: {$guide['title']} ({$site}/{$slug}/) -->\n\n".trim($rebase($guideMarkdown[$slug]))."\n";
        }

        return implode("\n---\n\n", $parts);
    }

    private function catalogJson(string $site): string
    {
        $guides = [];
        foreach ($this->guides->all() as $slug => $guide) {
            $guides[] = [
                'slug' => $slug,
                'section' => $guide['section'],
                'title' => $guide['title'],
                'description' => $guide['description'],
                'url' => $site.'/'.$slug.'/',
                'markdownUrl' => $site.'/'.$slug.'.md',
                'sourceFile' => $guide['file'],
            ];
        }

        $allGuides = $this->guides->all();
        $entryPoints = ['home' => $site.'/'];
        if (isset($allGuides['install'])) {
            $entryPoints['install'] = $site.'/install/';
        }
        if (isset($allGuides['docs'])) {
            $entryPoints['docs'] = $site.'/docs/';
        }
        if (isset($allGuides['changelog'])) {
            $entryPoints['changelog'] = $site.'/changelog/';
        }
        $entryPoints['llms'] = $site.'/llms.txt';

        $payload = array_filter([
            'name' => $this->config['name'],
            'package' => $this->config['package'] ?? null,
            'description' => $this->config['description'],
            'version' => $this->release,
            'ref' => $this->ref,
            'lastmod' => $this->lastmod,
            'siteUrl' => $site.'/',
            'entryPoints' => $entryPoints,
            'repository' => $this->config['repository'],
            'packagist' => $this->config['packagist'] ?? null,
            'installCommand' => $this->config['install']['command'] ?? null,
            'llms' => $site.'/llms.txt',
            'llmsFull' => $site.'/llms-full.txt',
            'sitemap' => $site.'/sitemap.xml',
            'highlights' => $this->config['highlights'] ?? null,
            'guides' => $guides,
            'ecosystem' => $this->config['ecosystem'] ?? null,
        ], static fn (mixed $v): bool => null !== $v && [] !== $v);

        return json_encode($payload, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * Verifies that every internal href/src emitted in built HTML resolves to an emitted file inside $output.
     */
    private function verifyInternalLinks(string $output): void
    {
        $broken = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($output, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.html')) {
                continue;
            }
            $html = (string) file_get_contents($file->getPathname());
            if (!preg_match_all('/\b(?:href|src)="([^"]+)"/i', $html, $matches)) {
                continue;
            }
            foreach ($matches[1] as $raw) {
                $target = html_entity_decode($raw, \ENT_QUOTES | \ENT_HTML5);
                if ('' === $target || str_starts_with($target, '#') || preg_match('#^(?:https?:|mailto:|data:)#i', $target)) {
                    continue;
                }
                $pathOnly = explode('#', explode('?', $target, 2)[0], 2)[0];
                if ('' !== $this->basePath) {
                    if ($pathOnly === $this->basePath) {
                        $relative = '/';
                    } elseif (str_starts_with($pathOnly, $this->basePath.'/')) {
                        $relative = substr($pathOnly, strlen($this->basePath));
                    } else {
                        $broken[] = $file->getPathname().' -> '.$target.' (outside base path '.$this->basePath.')';
                        continue;
                    }
                } else {
                    $relative = $pathOnly;
                }

                $candidate = $output.'/'.ltrim($relative, '/');
                if (str_ends_with($relative, '/')) {
                    $candidate .= 'index.html';
                }
                if (!is_file($candidate)) {
                    $broken[] = $file->getPathname().' -> '.$target.' (missing '.$candidate.')';
                }
            }
        }

        if ([] !== $broken) {
            throw new \RuntimeException("Broken internal website links:\n- ".implode("\n- ", $broken));
        }
    }
}
