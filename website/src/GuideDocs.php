<?php

declare(strict_types=1);

namespace Xormania\Website;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\NodeIterator;
use League\CommonMark\Node\RawMarkupContainerInterface;
use League\CommonMark\Node\StringContainerHelper;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Renders repository Markdown guides into HTML (with H2 table of contents and rewritten links)
 * and portable standalone Markdown copies for AEO/LLM consumers.
 */
final class GuideDocs
{
    /** @var array<string, array{section: string, file: string, title: string, description: string}> */
    private readonly array $guides;

    /**
     * @param array<string, array{section: string, file: string, title: string, description: string}> $guides
     */
    public function __construct(
        private readonly string $sourceRoot,
        private readonly string $repository,
        private readonly string $basePath,
        array $guides,
    ) {
        foreach ($guides as $slug => $guide) {
            if (!preg_match('/^[a-z][a-z0-9-]*$/D', (string) $slug)
                || in_array($slug, ['assets', 'website-assets'], true)
                || !isset($guide['file'], $guide['title'], $guide['description'], $guide['section'])
                || '' === trim($guide['section'])) {
                throw new \InvalidArgumentException('Invalid guide entry: '.$slug);
            }
        }
        $this->guides = $guides;
    }

    /** @return array<string, array{section: string, file: string, title: string, description: string}> */
    public function all(): array
    {
        return $this->guides;
    }

    /** @return list<array{title: string, guides: array<string, array{section: string, file: string, title: string, description: string}>}> */
    public function sections(): array
    {
        $sections = [];
        foreach ($this->guides as $slug => $guide) {
            $title = $guide['section'];
            $sections[$title] ??= ['title' => $title, 'guides' => []];
            $sections[$title]['guides'][$slug] = $guide;
        }

        return array_values($sections);
    }

    /**
     * @return array{doc: string, guide_toc: list<array{id: string, title: string}>}
     */
    public function render(string $name, string $ref): array
    {
        $environment = new Environment([
            'heading_permalink' => [
                'insert' => 'none',
                'apply_id_to_heading' => true,
                'id_prefix' => '',
                'fragment_prefix' => '',
            ],
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new TableExtension());
        $environment->addExtension(new HeadingPermalinkExtension());

        $result = (new MarkdownConverter($environment))->convert($this->source($name));
        $contents = [];
        foreach ($result->getDocument()->iterator(NodeIterator::FLAG_BLOCKS_ONLY) as $node) {
            if ($node instanceof Heading && 2 === $node->getLevel()) {
                $id = $node->data->get('attributes/id');
                if (is_string($id) && '' !== $id) {
                    $contents[] = [
                        'id' => $id,
                        'title' => StringContainerHelper::getChildText($node, [RawMarkupContainerInterface::class]),
                    ];
                }
            }
        }

        $dir = \dirname($this->guides[$name]['file']);
        $dir = '.' === $dir ? '' : $dir;
        $blobPrefix = rtrim($this->repository, '/').'/blob/';
        $html = DocMarkup::focusableScrolling($result->getContent());
        $html = DocMarkup::resolveHtmlLinks($html, $dir, fn (string $path): string => match (true) {
            null !== $slug = $this->slugForFile($path) => $this->guideUrl($slug),
            default => $this->repositoryUrl($path, $ref),
        }, $blobPrefix);
        $html = DocMarkup::resolveHtmlImages($html, $dir, fn (string $path): string => $this->rawUrl($path, $ref));

        return ['doc' => $html, 'guide_toc' => $contents];
    }

    public function markdown(string $name, string $ref): string
    {
        $dir = \dirname($this->guides[$name]['file']);
        $dir = '.' === $dir ? '' : $dir;
        $blobPrefix = rtrim($this->repository, '/').'/blob/';

        return DocMarkup::resolveMarkdownLinks($this->source($name), $dir, fn (string $path): string => match (true) {
            null !== $slug = $this->slugForFile($path) => $slug.'.md',
            default => $this->repositoryUrl($path, $ref),
        }, $blobPrefix);
    }

    public function slugForFile(string $path): ?string
    {
        foreach ($this->guides as $slug => $guide) {
            if ($guide['file'] === $path) {
                return $slug;
            }
        }

        return null;
    }

    private function guideUrl(string $slug): string
    {
        return $this->basePath.'/'.$slug.'/';
    }

    private function repositoryUrl(string $path, string $ref): string
    {
        return rtrim($this->repository, '/').'/blob/'.$ref.'/'.ltrim($path, '/');
    }

    private function rawUrl(string $path, string $ref): string
    {
        $raw = str_replace('https://github.com/', 'https://raw.githubusercontent.com/', rtrim($this->repository, '/'));

        return $raw.'/'.$ref.'/'.ltrim($path, '/');
    }

    private function source(string $name): string
    {
        $root = realpath($this->sourceRoot);
        if (false === $root) {
            throw new \RuntimeException('Unable to resolve source root: '.$this->sourceRoot);
        }
        $path = $root.'/'.$this->guides[$name]['file'];
        $resolved = realpath($path);
        if (false === $resolved || !str_starts_with($resolved, $root.\DIRECTORY_SEPARATOR) || !str_ends_with($resolved, '.md') || !is_file($resolved)) {
            throw new \RuntimeException('Guide source must be a Markdown file inside the repository: '.$name);
        }

        return DocMarkup::stripFrontMatter((new Filesystem())->readFile($resolved));
    }
}
