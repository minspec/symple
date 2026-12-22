<?php

declare(strict_types=1);

namespace Minspec\Symple\Adapter\Twig;

use Twig\Environment;
use Twig\Extension\SandboxBridgeExtension;
use Twig\Loader\ArrayLoader;
use Twig\Node\EmbedNode;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\Binary\ElvisBinary;
use Twig\Node\Expression\Binary\NullCoalesceBinary;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\Ternary\ConditionalTernary;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\Node\Nodes;
use Twig\Source;
use Twig\TokenStream;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

/** Static analysis only. Never load the application's Twig environment or execute extensions. */
final class TemplateParser
{
    public const TEMPLATE_FUNCTIONS = ['include', 'include_only', 'source', 'render_sandboxed'];

    private readonly Environment $twig;

    public function __construct()
    {
        $this->twig = new Environment(new ArrayLoader([]), ['autoescape' => false]);
        $this->twig->addExtension(new SandboxBridgeExtension());
        $this->twig->registerUndefinedFunctionCallback(static fn (string $name): TwigFunction => new TwigFunction($name, static fn (): null => null));
        $this->twig->registerUndefinedFilterCallback(static fn (string $name): TwigFilter => new TwigFilter($name, static fn (): null => null));
        $this->twig->registerUndefinedTestCallback(static fn (string $name): TwigTest => new TwigTest($name, static fn (): bool => false));

        foreach (['trans', 'stopwatch', 'form_theme', 'trans_default_domain', 'props', 'component', ComponentMarkup::SLOT] as $tag) {
            $this->twig->addTokenParser(new SymfonyTagParser($tag));
        }
    }

    public function tokenize(Source $source): TokenStream
    {
        return $this->twig->tokenize($source);
    }

    public function parse(Source $source): ModuleNode
    {
        $stream = $this->tokenize($source);
        $components = [];
        if (str_contains($source->getCode(), '<twig:') || str_contains($source->getCode(), '</twig:')) {
            [$stream, $components] = (new ComponentMarkup())->scan($stream);
        }

        $ast = $this->twig->parse($stream);
        if ([] !== $components) {
            $ast->setNode('symple_components', new Nodes($components));
        }
        // A component can own embeds even when the root module has none.
        if (str_contains($source->getCode(), 'embed')) {
            self::exposeEmbeds($ast);
        }

        return $ast;
    }

    /**
     * Twig stores each embedded module outside the traversable tree. Its parent
     * is the embed target. Expose that expression once, alongside its local blocks.
     *
     * @param array<int, ModuleNode> $modules
     */
    private static function exposeEmbeds(Node $node, array $modules = []): void
    {
        if ($node instanceof ModuleNode) {
            $modules = [];
            foreach ($node->getAttribute('embedded_templates') as $module) {
                $modules[$module->getAttribute('index')] = $module;
            }
        } elseif ($node instanceof EmbedNode) {
            $module = $modules[$node->getAttribute('index')];
            $node->setNode('expr', $module->getNode('parent'));
            $module->removeNode('parent');
            $node->setNode('body', $module);
        }
        foreach ($node as $child) {
            self::exposeEmbeds($child, $modules);
        }
    }

    /** Named arguments can appear in any order. Never mistake the context for the target. */
    public static function targetArgument(FunctionExpression $node): ?Node
    {
        $args = $node->getNode('arguments');
        if ($args->hasNode(0)) {
            return $args->getNode(0);
        }

        $names = match ($node->getAttribute('name')) {
            'include', 'include_only' => ['template'],
            'source', 'render_sandboxed', 'component', 'path', 'url' => ['name'],
            'stimulus_controller' => ['controller_name', 'controllerName'],
            'trans' => ['message'],
            default => [],
        };
        foreach ($names as $name) {
            if ($args->hasNode($name)) {
                return $args->getNode($name);
            }
        }

        return null;
    }

    /** @return array{domain: string, keys: list<string>} */
    public static function translationTargets(FilterExpression|FunctionExpression $node): array
    {
        $filter = $node instanceof FilterExpression;
        $message = $filter ? $node->getNode('node') : self::targetArgument($node);
        $args = iterator_to_array($node->getNode('arguments'));
        $domain = $args['domain'] ?? $args[$filter ? 1 : 2] ?? null;
        $value = $domain instanceof ConstantExpression ? $domain->getAttribute('value') : null;

        return [
            'domain' => is_string($value) && '' !== $value ? $value : 'messages',
            'keys' => self::extractStrings($message)['literals'],
        ];
    }

    /**
     * Recursively extract static string targets from Twig AST expressions
     * (constants, ternaries, fallback expressions, arrays) and report whether any branch is dynamic.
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
        if ($expr instanceof ConditionalTernary || $expr instanceof NullCoalesceBinary || $expr instanceof ElvisBinary) {
            $branches = [$expr->getNode('left'), $expr->getNode('right')];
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
