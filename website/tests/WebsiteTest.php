<?php

declare(strict_types=1);

namespace Xormania\Website\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Xormania\Website\DocMarkup;
use Xormania\Website\Website;

final class WebsiteTest extends TestCase
{
    private string $outputDir;

    protected function setUp(): void
    {
        $this->outputDir = sys_get_temp_dir().'/xormania-website-test-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->outputDir);
    }

    public function testBuildsCompleteSeoAndAeoStaticSite(): void
    {
        $sourceRoot = dirname(__DIR__, 2);
        $config = json_decode((string) file_get_contents($sourceRoot.'/website/site.json'), true, flags: \JSON_THROW_ON_ERROR);
        $repoSlug = basename((string) $config['repository']);
        $basePath = '/'.$repoSlug;
        $siteUrl = Website::pagesUrl((string) $config['repository'], $basePath);

        $website = new Website(
            $sourceRoot,
            $basePath,
            $siteUrl,
            release: '1.2.3',
            branch: 'main',
            commit: str_repeat('a', 40),
            lastmod: '2026-12-05',
        );
        $website->build($this->outputDir, checkLinks: true);

        $indexHtml = (string) file_get_contents($this->outputDir.'/index.html');
        self::assertStringContainsString('<link rel="canonical" href="'.$siteUrl.'/">', $indexHtml);
        self::assertStringContainsString('<meta name="robots" content="index, follow">', $indexHtml);
        self::assertStringContainsString('<meta property="og:image" content="'.$siteUrl.'/website-assets/og-image.jpg">', $indexHtml);
        self::assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $indexHtml);
        self::assertStringContainsString('<link rel="alternate" type="text/plain" href="'.$basePath.'/llms.txt"', $indexHtml);
        self::assertStringContainsString('<link rel="alternate" type="text/plain" href="'.$basePath.'/llms-full.txt"', $indexHtml);
        self::assertStringContainsString('<link rel="alternate" type="application/json" href="'.$basePath.'/catalog.json"', $indexHtml);
        self::assertStringContainsString('alt="'.$config['name'].' logo"', $indexHtml);
        self::assertMatchesRegularExpression('#<link rel="stylesheet" href="'.preg_quote($basePath, '#').'/website-assets/(site\.[0-9a-f]{8}\.css)">#', $indexHtml);
        preg_match('#<link rel="stylesheet" href="'.preg_quote($basePath, '#').'/website-assets/(site\.[0-9a-f]{8}\.css)">#', $indexHtml, $cssMatch);
        $emittedCss = (string) file_get_contents($this->outputDir.'/website-assets/'.$cssMatch[1]);
        self::assertStringContainsString('@view-transition{navigation:auto}', $indexHtml);
        self::assertStringNotContainsString('.doc-tabs', $emittedCss);

        self::assertMatchesRegularExpression('#<script type="module" src="'.preg_quote($basePath, '#').'/website-assets/(site\.[0-9a-f]{8}\.js)"></script>#', $indexHtml, 'Site script loads as a hashed ES module');
        preg_match('#<script type="module" src="'.preg_quote($basePath, '#').'/website-assets/(site\.[0-9a-f]{8}\.js)"></script>#', $indexHtml, $jsMatch);
        $emittedJs = (string) file_get_contents($this->outputDir.'/website-assets/'.$jsMatch[1]);
        self::assertStringNotContainsString('data-tabs', $emittedJs);
        self::assertStringContainsString('copy-btn', $emittedJs);
        self::assertStringContainsString('speculationrules', $emittedJs);
        self::assertSame(1, substr_count($emittedJs, "\n"), 'Emitted ES module JS is minified onto a single line');
        self::assertLessThan(13000, strlen($emittedJs), 'Minified ES module stays compact');
        self::assertStringNotContainsString('copy-btn', $indexHtml, 'Progressive controls stay out of static HTML for crawlers and agents');
        self::assertStringNotContainsString('guide-filter-input', $indexHtml, 'Guide filter is progressively enhanced in JS');
        self::assertStringContainsString('class="nav-toggle"', $indexHtml);
        self::assertStringContainsString('Documentation for release', $indexHtml);
        self::assertStringContainsString('1.2.3', $indexHtml);

        self::assertMatchesRegularExpression('#<script type="application/ld\+json">(.*?)</script>#s', $indexHtml);
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $indexHtml, $jsonLdMatch);
        $homeGraph = json_decode($jsonLdMatch[1], true, flags: \JSON_THROW_ON_ERROR);
        $homeTypes = array_column($homeGraph['@graph'], '@type');
        self::assertSame(['WebSite', 'SoftwareSourceCode', 'ItemList'], $homeTypes);

        foreach ($config['guides'] as $slug => $guide) {
            $htmlFile = $this->outputDir.'/'.$slug.'/index.html';
            $mdFile = $this->outputDir.'/'.$slug.'.md';
            self::assertFileExists($htmlFile);
            self::assertFileExists($mdFile);

            $html = (string) file_get_contents($htmlFile);
            self::assertStringContainsString('<link rel="canonical" href="'.$siteUrl.'/'.$slug.'/">', $html);
            self::assertStringContainsString('<link rel="alternate" type="text/markdown" href="'.$basePath.'/'.$slug.'.md">', $html);
            self::assertStringNotContainsString("\n---\nname:", (string) file_get_contents($mdFile));

            preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $guideLdMatch);
            $guideGraph = json_decode($guideLdMatch[1], true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(['TechArticle', 'BreadcrumbList'], array_column($guideGraph['@graph'], '@type'));
        }

        $htmlIterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->outputDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($htmlIterator as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.html')) {
                continue;
            }
            $pageHtml = (string) file_get_contents($file->getPathname());
            if (preg_match_all('/<img\b[^>]*>/i', $pageHtml, $imgMatches)) {
                foreach ($imgMatches[0] as $imgTag) {
                    self::assertMatchesRegularExpression('/\balt="[^"]+"/', $imgTag, 'Every <img> needs a non-empty alt attribute: '.$file->getPathname());
                }
            }
        }

        self::assertFileExists($this->outputDir.'/website-assets/og-image.jpg');
        self::assertFileExists($this->outputDir.'/sitemap.xml');
        self::assertFileExists($this->outputDir.'/robots.txt');
        self::assertFileExists($this->outputDir.'/llms.txt');
        self::assertFileExists($this->outputDir.'/llms-full.txt');
        self::assertFileExists($this->outputDir.'/catalog.json');
        self::assertFileExists($this->outputDir.'/404.html');
        self::assertFileExists($this->outputDir.'/release.json');

        $sitemap = (string) file_get_contents($this->outputDir.'/sitemap.xml');
        self::assertStringContainsString('<loc>'.$siteUrl.'/</loc><lastmod>2026-12-05</lastmod>', $sitemap);

        $robots = (string) file_get_contents($this->outputDir.'/robots.txt');
        self::assertStringContainsString('Sitemap: '.$siteUrl.'/sitemap.xml', $robots);

        $notFound = (string) file_get_contents($this->outputDir.'/404.html');
        self::assertStringContainsString('<meta name="robots" content="noindex">', $notFound);

        $catalog = json_decode((string) file_get_contents($this->outputDir.'/catalog.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('1.2.3', $catalog['version']);
        self::assertSame('1.2.3', $catalog['ref']);
        self::assertSame([
            'home' => $siteUrl.'/',
            'install' => $siteUrl.'/install/',
            'docs' => $siteUrl.'/docs/',
            'changelog' => $siteUrl.'/changelog/',
            'llms' => $siteUrl.'/llms.txt',
        ], $catalog['entryPoints']);
        self::assertCount(count($config['guides']), $catalog['guides']);

        $release = json_decode((string) file_get_contents($this->outputDir.'/release.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('1.2.3', $release['version']);
        self::assertSame('1.2.3', $release['ref']);
        self::assertSame(str_repeat('a', 40), $release['commit']);
    }

    public function testBuildsMainBranchSiteWithCommitMetadata(): void
    {
        $sourceRoot = dirname(__DIR__, 2);
        $config = json_decode((string) file_get_contents($sourceRoot.'/website/site.json'), true, flags: \JSON_THROW_ON_ERROR);
        $repoSlug = basename((string) $config['repository']);
        $basePath = '/'.$repoSlug;
        $siteUrl = Website::pagesUrl((string) $config['repository'], $basePath);
        $commit = str_repeat('b', 40);

        $website = new Website(
            $sourceRoot,
            $basePath,
            $siteUrl,
            release: null,
            branch: 'main',
            commit: $commit,
            lastmod: '2026-12-05',
        );
        $website->build($this->outputDir, checkLinks: true);

        self::assertFileExists($this->outputDir.'/install/index.html');
        self::assertFileExists($this->outputDir.'/docs/index.html');
        self::assertFileExists($this->outputDir.'/changelog/index.html');
        self::assertFileExists($this->outputDir.'/release.json');

        $release = json_decode((string) file_get_contents($this->outputDir.'/release.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('version', $release);
        self::assertSame('main', $release['ref']);
        self::assertSame($commit, $release['commit']);

        $catalog = json_decode((string) file_get_contents($this->outputDir.'/catalog.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('version', $catalog);
        self::assertSame('main', $catalog['ref']);
        self::assertSame([
            'home' => $siteUrl.'/',
            'install' => $siteUrl.'/install/',
            'docs' => $siteUrl.'/docs/',
            'changelog' => $siteUrl.'/changelog/',
            'llms' => $siteUrl.'/llms.txt',
        ], $catalog['entryPoints']);
    }

    public function testStripsYamlFrontMatterFromSkillDocuments(): void
    {
        $raw = "---\nname: sample-skill\ndescription: Demo\n---\n\n# Sample Skill\n\nBody text.\n";
        self::assertSame("# Sample Skill\n\nBody text.\n", DocMarkup::stripFrontMatter($raw));
    }

    public function testHoverRulesDoNotShiftBoxesOrText(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__).'/assets/site.css');
        preg_match_all('/([^{}@]+)\{([^{}]*)\}/', $css, $matches, \PREG_SET_ORDER);

        $offending = [];
        foreach ($matches as $rule) {
            $selector = trim(preg_replace('/\s+/', ' ', $rule[1]) ?? $rule[1]);
            $declarations = $rule[2];
            if (!str_contains($selector, ':hover')) {
                continue;
            }
            // Underline pseudo-elements grow in place without moving boxes or text.
            $nonUnderlineHover = array_filter(
                array_map('trim', explode(',', $selector)),
                static fn (string $part): bool => str_contains($part, ':hover') && !str_ends_with($part, '::after'),
            );
            if ([] === $nonUnderlineHover) {
                continue;
            }
            if (1 === preg_match('/\b(?:transform|translate|scale)\s*:/i', $declarations)) {
                $offending[] = $selector;
            }
        }

        self::assertSame([], $offending, 'Hover rules must not move boxes, logos, or text via transform/translate/scale.');
    }
}
