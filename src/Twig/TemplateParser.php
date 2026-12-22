<?php

declare(strict_types=1);

namespace Minspec\Symple\Twig;

use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Node\ModuleNode;
use Twig\Node\Nodes;
use Twig\Source;
use Twig\TwigFilter;
use Twig\TwigFunction;

/** Static analysis only. Never load the application's Twig environment or execute extensions. */
final class TemplateParser
{
    private readonly Environment $twig;

    public function __construct()
    {
        $this->twig = new Environment(new ArrayLoader([]), ['autoescape' => false]);
        $this->twig->registerUndefinedFunctionCallback(static fn (string $name): TwigFunction => new TwigFunction($name, static fn (): null => null));
        $this->twig->registerUndefinedFilterCallback(static fn (string $name): TwigFilter => new TwigFilter($name, static fn (): null => null));

        foreach (['trans', 'stopwatch', 'form_theme', 'trans_default_domain', 'props', 'component'] as $tag) {
            $this->twig->addTokenParser(new SymfonyTagParser($tag));
        }
    }

    public function parse(Source $source): ModuleNode
    {
        $stream = $this->twig->tokenize($source);
        if (!str_contains($source->getCode(), '<twig:')) {
            return $this->twig->parse($stream);
        }

        [$stream, $components] = (new ComponentMarkup())->scan($stream);
        $ast = $this->twig->parse($stream);
        $ast->setNode('symple_components', new Nodes($components));

        return $ast;
    }

    public static function componentName(string $template): ?string
    {
        if (!str_starts_with($template, 'components/') || !str_ends_with($template, '.html.twig')) {
            return null;
        }

        $path = substr($template, strlen('components/'), -strlen('.html.twig'));

        return '' === $path ? null : str_replace('/', ':', $path);
    }
}
