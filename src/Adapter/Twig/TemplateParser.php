<?php

declare(strict_types=1);

namespace Minspec\Symple\Adapter\Twig;

use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\Ternary\ConditionalTernary;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\Node\Nodes;
use Twig\Source;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

/** Static analysis only. Never load the application's Twig environment or execute extensions. */
final class TemplateParser
{
    private readonly Environment $twig;

    public function __construct()
    {
        $this->twig = new Environment(new ArrayLoader([]), ['autoescape' => false]);
        $this->twig->registerUndefinedFunctionCallback(static fn (string $name): TwigFunction => new TwigFunction($name, static fn (): null => null));
        $this->twig->registerUndefinedFilterCallback(static fn (string $name): TwigFilter => new TwigFilter($name, static fn (): null => null));
        if (method_exists($this->twig, 'registerUndefinedTestCallback')) {
            $this->twig->registerUndefinedTestCallback(static fn (string $name): TwigTest => new TwigTest($name, static fn (): bool => false));
        }

        foreach (['trans', 'stopwatch', 'form_theme', 'trans_default_domain', 'props', 'component', ComponentMarkup::SLOT] as $tag) {
            $this->twig->addTokenParser(new SymfonyTagParser($tag));
        }
    }

    public function parse(Source $source): ModuleNode
    {
        $stream = $this->twig->tokenize($source);
        if (!str_contains($source->getCode(), '<twig:') && !str_contains($source->getCode(), '</twig:')) {
            return $this->twig->parse($stream);
        }

        [$stream, $components] = (new ComponentMarkup())->scan($stream);
        $ast = $this->twig->parse($stream);
        $ast->setNode('symple_components', new Nodes($components));

        return $ast;
    }

    /**
     * Recursively extract static string targets from Twig AST expressions
     * (constants, ternaries, arrays) and report whether any branch is dynamic.
     *
     * @return array{literals: list<string>, dynamic: bool}
     */
    public static function extractStrings(?Node $expr): array
    {
        if ($expr instanceof ConstantExpression) {
            $val = $expr->getAttribute('value');

            return is_string($val) && '' !== $val
                ? ['literals' => [$val], 'dynamic' => false]
                : ['literals' => [], 'dynamic' => false];
        }
        $branches = [];
        if ($expr instanceof ConditionalTernary) {
            foreach (['left', 'right', 'expr2', 'expr3'] as $branch) {
                if ($expr->hasNode($branch)) {
                    $branches[] = $expr->getNode($branch);
                }
            }
        } elseif ($expr instanceof ArrayExpression) {
            $branches = array_column($expr->getKeyValuePairs(), 'value');
        } else {
            return ['literals' => [], 'dynamic' => true];
        }

        $literals = [];
        $dynamic = false;
        foreach ($branches as $branch) {
            $sub = self::extractStrings($branch);
            array_push($literals, ...$sub['literals']);
            $dynamic = $dynamic || $sub['dynamic'];
        }

        return ['literals' => array_values(array_unique($literals)), 'dynamic' => $dynamic];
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
