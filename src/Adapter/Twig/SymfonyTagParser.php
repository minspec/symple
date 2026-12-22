<?php

declare(strict_types=1);

namespace Minspec\Symple\Adapter\Twig;

use Twig\Node\BlockNode;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\Variable\ContextVariable;
use Twig\Node\Node;
use Twig\Node\Nodes;
use Twig\Token;
use Twig\TokenParser\AbstractTokenParser;

/** Parse the parts of Symfony tags needed for static references and traversal. */
final class SymfonyTagParser extends AbstractTokenParser
{
    public function __construct(private readonly string $tag)
    {
    }

    public function getTag(): string
    {
        return $this->tag;
    }

    public function parse(Token $token): Node
    {
        $stream = $this->parser->getStream();
        $line = $token->getLine();
        if ('component' === $this->tag) {
            return $this->component($line);
        }
        if (ComponentMarkup::SLOT === $this->tag) {
            // Keep the body traversable without registering its name on the outer template.
            $name = $stream->expect(Token::NAME_TYPE)->getValue();
            if ($stream->nextIf(Token::BLOCK_END_TYPE)) {
                $body = $this->parser->subparse(static fn (Token $t): bool => $t->test('endblock'), true);
                $stream->nextIf(Token::NAME_TYPE, $name);
            } else {
                $body = $this->parser->parseExpression();
            }
            $stream->expect(Token::BLOCK_END_TYPE);

            return new BlockNode($name, $body, $line);
        }
        if ('props' === $this->tag) {
            $props = [];
            $defaults = [];
            while (!$stream->test(Token::BLOCK_END_TYPE)) {
                $name = $stream->expect(Token::NAME_TYPE);
                $props[$name->getValue()] = $name->getLine();
                if ($stream->nextIf(Token::OPERATOR_TYPE, '=')) {
                    $defaults[] = $this->parser->parseExpression();
                }
                if (!$stream->nextIf(Token::PUNCTUATION_TYPE, ',')) {
                    break;
                }
            }
            $stream->expect(Token::BLOCK_END_TYPE);

            // Keep default expressions traversable, but never export their values.
            $node = new Nodes($defaults, $line);
            $node->setAttribute('declared_props', $props);

            return $node;
        }

        $themes = [];
        while (!$stream->test(Token::BLOCK_END_TYPE)) {
            $arg = $stream->next();
            if ('form_theme' === $this->tag && $arg->test(Token::STRING_TYPE) && '' !== $arg->getValue()) {
                $themes[] = $arg->getValue();
            }
        }
        $stream->expect(Token::BLOCK_END_TYPE);

        $children = [];
        if (in_array($this->tag, ['trans', 'stopwatch'], true)) {
            $children['body'] = $this->parser->subparse(fn (Token $t): bool => $t->test('end'.$this->tag), true);
            while (!$stream->test(Token::BLOCK_END_TYPE)) {
                $stream->next();
            }
            $stream->expect(Token::BLOCK_END_TYPE);
        }

        $node = new Nodes($children, $line);
        if ('form_theme' === $this->tag) {
            $node->setAttribute('form_themes', $themes);
        }

        return $node;
    }

    private function component(int $line): ComponentNode
    {
        $stream = $this->parser->getStream();
        $name = $this->parser->parseExpression();
        // UX interprets a bare identifier as a component name and (name) as a variable.
        if ($name instanceof ContextVariable && !$name->hasExplicitParentheses()) {
            $name = new ConstantExpression($name->getAttribute('name'), $name->getTemplateLine());
        }
        $children = [];
        if ($stream->nextIf('with')) {
            $children['props'] = $this->parser->parseExpression();
        }
        $stream->nextIf('only');
        $stream->expect(Token::BLOCK_END_TYPE);

        // Each invocation owns its blocks. Reusing a slot name must not
        // redeclare that block on the containing template.
        $hasChildren = !$stream->test(Token::BLOCK_START_TYPE) || !$stream->look()->test('endcomponent');
        $module = $this->parser->parse($stream, static fn (Token $t): bool => $t->test('endcomponent'), true);
        $stream->expect(Token::BLOCK_END_TYPE);
        $children['body'] = $module;
        $slots = array_keys(iterator_to_array($module->getNode('blocks')));
        sort($slots, SORT_STRING);

        return new ComponentNode($name, $line, $children, [
            'self_closing' => false, 'has_children' => $hasChildren, 'slots' => $slots,
        ]);
    }
}
