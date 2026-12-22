<?php

declare(strict_types=1);

namespace Minspec\Website\Tests;

use Minspec\Website\DocMarkup;
use Minspec\Website\InlineMarkdownExtension;
use Minspec\Website\Website;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class WebsiteTest extends TestCase
{
    private string $outputDir;

    protected function setUp(): void
    {
        $this->outputDir = sys_get_temp_dir().'/minspec-website-test-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->outputDir);
    }

    public static function invalidSiteUrls(): iterable
    {
        foreach (['https:/docs', 'file:///docs', 'https://user:pass@example.org', 'https://example.org:99999', 'https://example.org/?', 'https://example.org/#'] as $url) {
            yield [$url];
        }
    }

    #[DataProvider('invalidSiteUrls')]
    public function testRejectsInvalidPublicUrls(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Website(dirname(__DIR__, 2), '', $url);
    }

    public function testInlineMarkdownEscapesInputAndCanOmitLinks(): void
    {
        $twig = new Environment(new ArrayLoader([
            'card.html.twig' => '{{ text|inline_markdown }} / {{ text|inline_markdown(false) }}',
        ]));
        $twig->addExtension(new InlineMarkdownExtension());

        self::assertSame(
            '<code>&lt;tag&gt;</code> <a href="https://example.org/">A &amp; B</a> / <code>&lt;tag&gt;</code> A &amp; B',
            $twig->render('card.html.twig', ['text' => '`<tag>` [A & B](https://example.org/)']),
        );
    }

    public function testBuildsCompleteSeoAndAeoStaticSite(): void
    {
        $sourceRoot = dirname(__DIR__, 2);
        $config = json_decode((string) file_get_contents($sourceRoot.'/website/site.json'), true, flags: \JSON_THROW_ON_ERROR);
        $basePath = '/'.basename((string) $config['repository']);
        $siteUrl = Website::pagesUrl((string) $config['repository'], $basePath);

        (new Website($sourceRoot, $basePath, $siteUrl, release: '1.2.3', branch: 'main', commit: str_repeat('a', 40), lastmod: '2026-12-05'))
            ->build($this->outputDir, checkLinks: true);

        $indexHtml = (string) file_get_contents($this->outputDir.'/index.html');
        self::assertStringContainsString('<link rel="canonical" href="'.$siteUrl.'/">', $indexHtml);
        self::assertStringContainsString('<meta name="robots" content="index, follow">', $indexHtml);
        self::assertStringContainsString('<meta property="og:image" content="'.$siteUrl.'/website-assets/og-image.jpg">', $indexHtml);
        self::assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $indexHtml);
        self::assertStringContainsString('<link rel="alternate" type="text/plain" href="'.$basePath.'/llms.txt"', $indexHtml);
        self::assertStringContainsString('<link rel="alternate" type="text/plain" href="'.$basePath.'/llms-full.txt"', $indexHtml);
        self::assertStringContainsString('<link rel="alternate" type="application/json" href="'.$basePath.'/catalog.json"', $indexHtml);
        self::assertStringContainsString('alt="'.$config['name'].' logo"', $indexHtml);
        self::assertStringContainsString('@view-transition{navigation:auto}', $indexHtml);
        self::assertStringContainsString('class="nav-toggle"', $indexHtml);
        self::assertStringContainsString('Documentation for release', $indexHtml);
        self::assertStringContainsString('1.2.3', $indexHtml);
        self::assertStringNotContainsString('copy-btn', $indexHtml);
        self::assertStringNotContainsString('guide-filter-input', $indexHtml);

        $cssMatch = $this->extractSingleMatch('#<link rel="stylesheet" href="'.preg_quote($basePath, '#').'/website-assets/(site\.[0-9a-f]{8}\.css)">#', $indexHtml);
        self::assertFileExists($this->outputDir.'/website-assets/'.$cssMatch);

        $jsMatch = $this->extractSingleMatch('#<script type="module" src="'.preg_quote($basePath, '#').'/website-assets/(site\.[0-9a-f]{8}\.js)"></script>#', $indexHtml);
        $emittedJs = (string) file_get_contents($this->outputDir.'/website-assets/'.$jsMatch);
        self::assertStringContainsString('copy-btn', $emittedJs);
        self::assertStringContainsString('speculationrules', $emittedJs);

        $homeLd = json_decode($this->extractSingleMatch('#<script type="application/ld\+json">(.*?)</script>#s', $indexHtml), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['WebSite', 'SoftwareSourceCode', 'ItemList'], array_column($homeLd['@graph'], '@type'));

        foreach (array_keys($config['guides']) as $slug) {
            $html = (string) file_get_contents($this->outputDir.'/'.$slug.'/index.html');
            $md = (string) file_get_contents($this->outputDir.'/'.$slug.'.md');
            self::assertStringContainsString('<link rel="canonical" href="'.$siteUrl.'/'.$slug.'/">', $html);
            self::assertStringContainsString('<link rel="alternate" type="text/markdown" href="'.$basePath.'/'.$slug.'.md">', $html);
            self::assertStringNotContainsString("\n---\nname:", $md);
            $guideLd = json_decode($this->extractSingleMatch('#<script type="application/ld\+json">(.*?)</script>#s', $html), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(['TechArticle', 'BreadcrumbList'], array_column($guideLd['@graph'], '@type'));
        }

        // Every emitted <img> carries a non-empty alt attribute.
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->outputDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.html')
                && preg_match_all('/<img\b[^>]*>/i', (string) file_get_contents($file->getPathname()), $imgs)) {
                foreach ($imgs[0] as $imgTag) {
                    self::assertMatchesRegularExpression('/\balt="[^"]+"/', $imgTag, $file->getPathname());
                }
            }
        }

        foreach (['website-assets/og-image.jpg', 'sitemap.xml', 'robots.txt', 'llms.txt', 'llms-full.txt', 'catalog.json', '404.html', 'release.json'] as $asset) {
            self::assertFileExists($this->outputDir.'/'.$asset);
        }
        self::assertStringContainsString('<loc>'.$siteUrl.'/</loc><lastmod>2026-12-05</lastmod>', (string) file_get_contents($this->outputDir.'/sitemap.xml'));
        self::assertStringContainsString('Sitemap: '.$siteUrl.'/sitemap.xml', (string) file_get_contents($this->outputDir.'/robots.txt'));
        self::assertStringContainsString('<meta name="robots" content="noindex">', (string) file_get_contents($this->outputDir.'/404.html'));

        $catalog = json_decode((string) file_get_contents($this->outputDir.'/catalog.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('1.2.3', $catalog['version']);
        self::assertCount(count($config['guides']), $catalog['guides']);
        $release = json_decode((string) file_get_contents($this->outputDir.'/release.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['1.2.3', '1.2.3', str_repeat('a', 40)], [$release['version'], $release['ref'], $release['commit']]);
    }

    public function testBuildsMainBranchSiteWithCommitMetadata(): void
    {
        $sourceRoot = dirname(__DIR__, 2);
        $config = json_decode((string) file_get_contents($sourceRoot.'/website/site.json'), true, flags: \JSON_THROW_ON_ERROR);
        $basePath = '/'.basename((string) $config['repository']);
        $siteUrl = Website::pagesUrl((string) $config['repository'], $basePath);
        $commit = str_repeat('b', 40);

        (new Website($sourceRoot, $basePath, $siteUrl, release: null, branch: 'main', commit: $commit, lastmod: '2026-12-05'))
            ->build($this->outputDir, checkLinks: true);

        $release = json_decode((string) file_get_contents($this->outputDir.'/release.json'), true, flags: \JSON_THROW_ON_ERROR);
        $catalog = json_decode((string) file_get_contents($this->outputDir.'/catalog.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('version', $release);
        self::assertArrayNotHasKey('version', $catalog);
        self::assertSame('main', $release['ref']);
        self::assertSame($commit, $release['commit']);
        self::assertSame('main', $catalog['ref']);
    }

    public function testStripsYamlFrontMatterAndHoverRulesAvoidLayoutShift(): void
    {
        self::assertSame("# Sample Skill\n\nBody text.\n", DocMarkup::stripFrontMatter("---\nname: sample-skill\ndescription: Demo\n---\n\n# Sample Skill\n\nBody text.\n"));

        $css = preg_replace('/\/\*.*?\*\//s', '', (string) file_get_contents(dirname(__DIR__).'/assets/site.css')) ?? '';
        preg_match_all('/([^{}@]+)\{([^{}]*)\}/', $css, $matches, \PREG_SET_ORDER);
        $offending = [];
        foreach ($matches as $rule) {
            $selector = trim(preg_replace('/\s+/', ' ', $rule[1]) ?? $rule[1]);
            if (!str_contains($selector, ':hover')) {
                continue;
            }
            $nonUnderlineHover = array_filter(
                array_map('trim', explode(',', $selector)),
                static fn (string $p): bool => str_contains($p, ':hover') && !str_ends_with($p, '::after'),
            );
            if ([] !== $nonUnderlineHover && 1 === preg_match('/\b(?:transform|translate|scale|top|margin|padding|font-weight)\s*:/i', $rule[2])) {
                $offending[] = $selector;
            }
        }
        self::assertSame([], $offending, 'Hover rules must not shift layout or boxes.');
    }

    private function extractSingleMatch(string $pattern, string $subject): string
    {
        self::assertSame(1, preg_match($pattern, $subject, $match), 'Pattern did not match: '.$pattern);

        return $match[1];
    }
}
