<?php

declare(strict_types=1);

namespace Minspec\Website;

use Twig\Attribute\AsTwigFilter;
use Twig\Extension\AttributeExtension;

final class InlineMarkdownExtension extends AttributeExtension
{
    #[AsTwigFilter('inline_markdown', isSafe: ['html'])]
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
