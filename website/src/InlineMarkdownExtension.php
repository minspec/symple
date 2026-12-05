<?php

declare(strict_types=1);

namespace Xormania\Website;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class InlineMarkdownExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('inline_markdown', self::render(...), ['is_safe' => ['html']]),
            new TwigFilter('plain_markdown', self::plain(...)),
        ];
    }

    public static function plain(string $markdown): string
    {
        $text = preg_replace('/`([^`]+)`/', '$1', $markdown) ?? $markdown;

        return preg_replace('/\[([^\]]+)\]\([^)\s]+\)/', '$1', $text) ?? $text;
    }

    public static function render(string $markdown, bool $links = true): string
    {
        $html = htmlspecialchars($markdown, \ENT_QUOTES | \ENT_SUBSTITUTE | \ENT_HTML5, 'UTF-8');
        $html = preg_replace('/`([^`]+)`/', '<code>$1</code>', $html) ?? $html;

        return preg_replace_callback(
            '/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/',
            static fn (array $match): string => $links ? \sprintf('<a href="%s">%s</a>', $match[2], $match[1]) : $match[1],
            $html,
        ) ?? $html;
    }
}
