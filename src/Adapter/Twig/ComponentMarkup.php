<?php

declare(strict_types=1);

namespace Minspec\Symple\Adapter\Twig;

use Twig\Error\SyntaxError;
use Twig\Node\Expression\ConstantExpression;
use Twig\Token;
use Twig\TokenStream;

/**
 * One template at a time. Only Twig text tokens contain markup. An opening tag
 * can span many tokens, including expressions containing quotes, ">" or braces.
 */
final class ComponentMarkup
{
    /** Internal tag, never accepted as an identifier by the Twig lexer. */
    public const SLOT = '#slot';

    /** @var list<array{name: string, target: ?string, line: int, scope: int, has_children: bool, slots: list<string>}> */
    private array $stack = [];
    private int $scope = 0;
    /** @var list<ComponentNode> */
    private array $components = [];
    private ?string $tag = null;
    private ?string $quote = null;
    private int $tagLine = 0;
    private bool $comment = false;

    /** @return array{TokenStream, list<ComponentNode>} */
    public function scan(TokenStream $stream): array
    {
        $tokens = [];
        $source = $stream->getSourceContext();
        $hasVerbatim = str_contains($source->getCode(), 'verbatim');
        while (!$stream->isEOF()) {
            $token = $stream->next();
            $tokens[] = $token;
            if ($token->test(Token::TEXT_TYPE)) {
                if ($hasVerbatim && $this->isVerbatim($source->getCode(), $token)) {
                    $this->markContent();
                } else {
                    $this->text($token->getValue(), $token->getLine());
                }
            } elseif ($token->test(Token::VAR_START_TYPE) || $token->test(Token::BLOCK_START_TYPE)) {
                if (null !== $this->tag) {
                    // Symfony UX expands {{ ...attrs }} inside an opening tag. Drop only
                    // the spread operator so Twig still parses the complete expression.
                    if (null === $this->quote && $token->test(Token::VAR_START_TYPE)
                        && $stream->test(Token::OPERATOR_TYPE, '...') && str_starts_with($this->tag, '<twig:')) {
                        $stream->next();
                    }
                    $this->tag .= "\0";
                } else {
                    $this->markContent();
                    if ($token->test(Token::BLOCK_START_TYPE)) {
                        $this->scanBlock($stream, $tokens);
                    }
                }
            }
        }
        $tokens[] = $stream->getCurrent();
        if (null !== $this->tag || [] !== $this->stack) {
            $line = null !== $this->tag ? $this->tagLine : $this->stack[array_key_last($this->stack)]['line'];
            throw new SyntaxError('Unclosed Twig component tag.', $line, $source);
        }

        return [new TokenStream($tokens, $source), $this->components];
    }

    /** @param list<Token> $tokens */
    private function scanBlock(TokenStream $stream, array &$tokens): void
    {
        // A native block belongs to the nearest component or embed.
        if ($stream->test(['component', 'embed'])) {
            ++$this->scope;
        } elseif ($stream->test(['endcomponent', 'endembed'])) {
            --$this->scope;
        } elseif ([] !== $this->stack && $stream->test('block') && $stream->look()->test(Token::NAME_TYPE)) {
            $index = array_key_last($this->stack);
            if ($this->scope === $this->stack[$index]['scope']) {
                $this->stack[$index]['slots'][] = $stream->look()->getValue();
                $tokens[] = new Token(Token::NAME_TYPE, self::SLOT, $stream->next()->getLine());
            }
        }
    }

    /** Twig emits the contents of verbatim regions as a single text token. */
    private function isVerbatim(string $code, Token $token): bool
    {
        $offset = method_exists($token, 'getOffset') ? $token->getOffset() : null;
        if (!$offset) {
            return false;
        }
        $start = strrpos($code, '{%', $offset - strlen($code) - 1);
        if (false === $start) {
            return false;
        }
        $tag = rtrim(substr($code, $start, $offset - $start));

        return str_ends_with($tag, '%}') && 'verbatim' === trim(substr($tag, 2, -2), " \t\r\n~-");
    }

    private function text(string $text, int $line): void
    {
        $length = strlen($text);
        for ($i = 0; $i < $length; ++$i) {
            $char = $text[$i];
            if ("\n" === $char) {
                ++$line;
            }
            if ($this->comment) {
                if ('-' === $char && 0 === substr_compare($text, '-->', $i, 3)) {
                    $this->comment = false;
                    $i += 2;
                }
                continue;
            }
            if (null === $this->tag) {
                if ('<' === $char && 0 === substr_compare($text, '<!--', $i, 4)) {
                    $this->comment = true;
                } elseif ('<' === $char && (0 === substr_compare($text, '<twig:', $i, 6) || 0 === substr_compare($text, '</twig:', $i, 7))) {
                    $this->tag = '<';
                    $this->tagLine = $line;
                } elseif (!ctype_space($char)) {
                    $this->markContent();
                }
                continue;
            }

            if (null !== $this->quote) {
                if ($char === $this->quote) {
                    $this->quote = null;
                }
            } elseif ('"' === $char || "'" === $char) {
                $this->quote = $char;
            } elseif ('>' === $char) {
                $this->finishTag($this->tag, $this->tagLine);
                $this->tag = null;
                continue;
            }
            $this->tag .= $char;
        }
    }

    private function markContent(): void
    {
        if ([] !== $this->stack) {
            $this->stack[array_key_last($this->stack)]['has_children'] = true;
        }
    }

    private function finishTag(string $tag, int $line): void
    {
        $closing = str_starts_with($tag, '</');
        $inside = rtrim(substr($tag, $closing ? 7 : 6));
        $selfClosing = str_ends_with($inside, '/');
        $name = substr($inside, 0, strcspn($inside, " \t\n\r/"));
        if ('' === $name || strspn($name, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_:@.-') !== strlen($name)) {
            throw new SyntaxError('Invalid Twig component name.', $line);
        }
        if ($closing) {
            $open = array_pop($this->stack);
            if (null === $open || $open['name'] !== $name) {
                throw new SyntaxError(sprintf('Unexpected closing tag "</twig:%s>".', $name), $line);
            }
            if ('block' === $name) {
                return;
            }
            $line = $open['line'];
            $target = $open['target'];
            $slots = array_values(array_unique($open['slots']));
            sort($slots, SORT_STRING);
            $hasChildren = $open['has_children'];
        } else {
            $this->markContent();
            // Slots must balance like components, but never create their own usage.
            if ('block' === $name) {
                $slot = $this->literalAttribute(substr($inside, strlen($name)), 'name');
                if (null === $slot || $selfClosing) {
                    throw new SyntaxError('Expected a paired Twig block with a name.', $line);
                }
                if ([] !== $this->stack) {
                    $this->stack[array_key_last($this->stack)]['slots'][] = $slot;
                }
            }
            $target = 'component' === strtolower($name) ? $this->literalAttribute(substr($inside, strlen($name)), 'is') : $name;
            if (!$selfClosing) {
                $this->stack[] = ['name' => $name, 'target' => $target, 'line' => $line, 'scope' => $this->scope, 'has_children' => false, 'slots' => []];

                return;
            }
            $slots = [];
            $hasChildren = false;
        }

        $this->components[] = new ComponentNode(null === $target ? null : new ConstantExpression($target, $line), $line, [], [
            'self_closing' => $selfClosing, 'has_children' => $hasChildren, 'slots' => $slots,
        ]);
    }

    private function literalAttribute(string $attrs, string $target): ?string
    {
        $length = strlen($attrs);
        $spaces = " \t\r\n";
        for ($i = 0; $i < $length;) {
            $i += strspn($attrs, $spaces, $i);
            $size = strcspn($attrs, $spaces.'=', $i);
            $key = substr($attrs, $i, $size);
            $i += $size;
            $i += strspn($attrs, $spaces, $i);
            if (($attrs[$i] ?? '') !== '=') {
                continue;
            }
            ++$i;
            $i += strspn($attrs, $spaces, $i);
            $quote = $attrs[$i] ?? '';
            if ('"' !== $quote && "'" !== $quote) {
                $i += strcspn($attrs, $spaces, $i);
                continue;
            }
            $start = ++$i;
            $i += strcspn($attrs, $quote, $i);
            $value = substr($attrs, $start, $i - $start);
            ++$i;
            if ($target === $key && '' !== $value && !str_contains($value, "\0")) {
                return $value;
            }
        }

        return null;
    }
}
